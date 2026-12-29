<?php

namespace App\Tests\Security;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Entity\User;
use App\Factory\UserFactory;
use App\Security\OAuthResourceOwner;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Token\AccessToken;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

final class OAuthAuthenticatorTest extends ApiTestCase
{
    use Factories;

    private const string PASSWORD = 'A-Very-Str0ng-Passw0rd!';

    /**
     * @param array<string, mixed> $claims returned by the identity provider
     */
    private static function createClientWithIdentityProvider(array $claims): Client
    {
        $client = self::createClient();
        $client->disableReboot();

        $oauthClient = self::createStub(OAuth2ClientInterface::class);
        $oauthClient->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'token']));
        $oauthClient->method('fetchUserFromToken')->willReturn(new OAuthResourceOwner(['sub' => '1', ...$claims]));
        $registry = self::createStub(ClientRegistry::class);
        $registry->method('getClient')->willReturn($oauthClient);

        $client->getContainer()->set('knpu.oauth2.registry', $registry);

        return $client;
    }

    private static function ssoLogin(Client $client): void
    {
        $client->request('GET', '/login/oauth/check', ['headers' => ['accept' => 'text/html']]);
        $client->getCookieJar()->clear();
    }

    private static function login(Client $client, string $email, string $password = self::PASSWORD): Response
    {
        $client->request('POST', '/api/login', ['json' => ['email' => $email, 'password' => $password]]);
        $response = $client->getKernelBrowser()->getResponse();
        $client->getCookieJar()->clear();

        return $response;
    }

    private static function getMe(Client $client, string $jwt): int
    {
        return $client->request('GET', '/api/me', ['auth_bearer' => $jwt])->getStatusCode();
    }

    public function testSsoLoginEvictsWhoeverRegisteredTheAddressBefore(): void
    {
        $email = Uuid::v4().'@example.com';
        $client = self::createClientWithIdentityProvider(['email' => $email]);

        // The attacker registers the address of a future SSO user, and keeps a valid token
        $client->request('POST', '/api/register', ['json' => ['email' => $email, 'password' => self::PASSWORD]]);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $jwt = json_decode(self::login($client, $email)->getContent(), true)['token'];
        $this->assertSame(Response::HTTP_OK, self::getMe($client, $jwt));
        sleep(1); // The issue date of a token is in seconds

        self::ssoLogin($client);
        $this->assertResponseRedirects('/');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, self::login($client, $email)->getStatusCode());
        $this->assertSame(Response::HTTP_UNAUTHORIZED, self::getMe($client, $jwt));

        // The owner stays signed in, including after signing in again
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $email]);
        $ownerJwt = self::getContainer()->get('lexik_jwt_authentication.jwt_manager')->create($user);
        self::ssoLogin($client);
        $this->assertSame(Response::HTTP_OK, self::getMe($client, $ownerJwt));
    }

    public function testSsoLoginKeepsThePasswordOfAVerifiedAccount(): void
    {
        $email = Uuid::v4().'@example.com';
        $client = self::createClientWithIdentityProvider(['email' => $email]);
        UserFactory::createOne([
            'email' => $email,
            'plainPassword' => self::PASSWORD,
            'createdAt' => new \DateTimeImmutable('-2 days'),
            'verifiedAt' => new \DateTimeImmutable('-1 day'),
        ]);

        self::ssoLogin($client);
        $this->assertResponseRedirects('/');
        $this->assertTrue(self::login($client, $email)->isSuccessful());
    }

    public function testSsoLoginIsRefusedWhenTheProviderReportsAnUnverifiedEmail(): void
    {
        $email = Uuid::v4().'@example.com';
        $client = self::createClientWithIdentityProvider(['email' => $email, 'email_verified' => false]);

        self::ssoLogin($client);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $email]));
    }
}
