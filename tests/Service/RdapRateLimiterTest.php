<?php

namespace App\Tests\Service;

use App\Service\RdapRateLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class RdapRateLimiterTest extends TestCase
{
    public function testRequestsAreLimited(): void
    {
        $limiter = $this->createLimiter(true);
        $limiter->consume();

        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->consume();
    }

    public function testNoLimitWhenFeaturesAreNotLimited(): void
    {
        $this->expectNotToPerformAssertions();

        $limiter = $this->createLimiter(false);
        $limiter->consume();
        $limiter->consume();
    }

    private function createLimiter(bool $limitedFeatures): RdapRateLimiter
    {
        $factory = new RateLimiterFactory(['id' => 'test', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage());
        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: ['REMOTE_ADDR' => '192.0.2.1']));

        return new RdapRateLimiter($factory, $factory, $this->createStub(Security::class), $requestStack, false, $limitedFeatures);
    }
}
