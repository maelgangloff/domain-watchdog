<?php

namespace App\Service;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

readonly class RdapRateLimiter
{
    public function __construct(
        private RateLimiterFactoryInterface $userRdapRequestsLimiter,
        private RateLimiterFactoryInterface $publicRdapRequestsLimiter,
        private Security $security,
        private RequestStack $requestStack,
        #[Autowire(param: 'kernel.debug')]
        private bool $debug,
        #[Autowire(param: 'limited_features')]
        private bool $limitedFeatures,
    ) {
    }

    /**
     * @throws TooManyRequestsHttpException when the user, or the IP address of an anonymous visitor, has no request left
     */
    public function consume(): void
    {
        if ($this->debug || !$this->limitedFeatures) {
            return;
        }

        $user = $this->security->getUser();
        $limiter = $user
            ? $this->userRdapRequestsLimiter->create($user->getUserIdentifier())
            : $this->publicRdapRequestsLimiter->create($this->requestStack->getCurrentRequest()->getClientIp());
        $limit = $limiter->consume();

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time());
        }
    }
}
