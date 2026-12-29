<?php

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Security\Authenticator\OAuth2Authenticator;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

class OAuthAuthenticator extends OAuth2Authenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly ClientRegistry $clientRegistry,
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $em,
        private readonly RouterInterface $router,
        private readonly JWTTokenManagerInterface $JWTManager,
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'http_secure_cookie')]
        protected bool $httpSecureCookie,
    ) {
    }

    /**
     * Called on every request to decide if this authenticator should be
     * used for the request. Returning `false` will cause this authenticator
     * to be skipped.
     */
    public function supports(Request $request): ?bool
    {
        return 'oauth_connect_check' === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): Passport
    {
        $client = $this->clientRegistry->getClient('oauth');
        $accessToken = $this->fetchAccessToken($client);

        return new SelfValidatingPassport(
            new UserBadge($accessToken->getToken(), function () use ($accessToken, $client) {
                /** @var OAuthResourceOwner $userFromToken */
                $userFromToken = $client->fetchUserFromToken($accessToken);

                if (!$userFromToken->isEmailVerified()) {
                    throw new CustomUserMessageAuthenticationException('Your email address is not verified by the identity provider.');
                }

                $existingUser = $this->userRepository->findOneBy(['email' => $userFromToken->getEmail()]);

                if ($existingUser) {
                    $this->revokeUnprovenCredentials($existingUser);

                    return $existingUser;
                }

                $user = (new User())->setCreatedAt(new \DateTimeImmutable());
                $user->setEmail($userFromToken->getEmail())->setVerifiedAt($user->getCreatedAt());
                $this->em->persist($user);
                $this->em->flush();

                return $user;
            })
        );
    }

    /**
     * Anyone may have registered this address if its ownership has never been proven (REGISTRATION_VERIFY_EMAIL=false,
     * or confirmation still pending). The identity provider now proves who the owner is, so the password chosen at
     * registration is removed. Updating the verification date also revokes the tokens issued until now.
     *
     * @see JWTRevocationListener
     */
    private function revokeUnprovenCredentials(User $user): void
    {
        // Without confirmation by email, both dates are set to the same value at registration
        $isEmailProven = null !== $user->getVerifiedAt() && $user->getVerifiedAt() > $user->getCreatedAt();

        if (null === $user->getPassword() || $isEmailProven) {
            return;
        }

        $user->setPassword(null)->setVerifiedAt(new \DateTimeImmutable());
        $this->em->flush();

        $this->logger->notice('The password of this user has been removed on SSO login, because the email address had never been verified', [
            'username' => $user->getUserIdentifier(),
        ]);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): RedirectResponse
    {
        $token = $this->JWTManager->create($token->getUser());
        $response = new RedirectResponse($this->router->generate('index'));
        $response->headers->setCookie(
            new Cookie(
                'BEARER',
                $token,
                time() + 604800, // expiration
                '/',
                null,
                $this->httpSecureCookie,
                true,
                false,
                'strict'
            )
        );

        return $response;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $message = strtr($exception->getMessageKey(), $exception->getMessageData());

        return new Response($message, Response::HTTP_UNAUTHORIZED);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new RedirectResponse(
            '/login/oauth',
            Response::HTTP_TEMPORARY_REDIRECT
        );
    }
}
