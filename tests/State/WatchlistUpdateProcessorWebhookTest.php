<?php

namespace App\Tests\State;

use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\State\ProcessorInterface;
use App\Config\ConnectorProvider;
use App\Entity\Connector;
use App\Entity\Domain;
use App\Entity\User;
use App\Entity\Watchlist;
use App\Service\ChatNotificationService;
use App\State\WatchlistUpdateProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class WatchlistUpdateProcessorWebhookTest extends TestCase
{
    public function testInternalWebhookIsRejectedWithoutDetails(): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn((new User())->setEmail('user@example.com'));
        $persistProcessor = $this->createMock(ProcessorInterface::class);
        $persistProcessor->expects($this->never())->method('process');

        $processor = new WatchlistUpdateProcessor(
            $security,
            new ParameterBag(['limited_features' => false]),
            $persistProcessor,
            new NullLogger(),
            new ChatNotificationService(new MockHttpClient(), new NullLogger()),
            new Container(),
        );

        try {
            $processor->process((new Watchlist())->setEnabled(true)->setWebhookDsn(['ntfy://169.254.169.254:80/topic?secureHttp=off']), new Post());
            $this->fail('The webhook should have been rejected');
        } catch (BadRequestHttpException $exception) {
            $this->assertStringNotContainsString('169.254.169.254', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function testMaximumNumberOfWatchlists(): void
    {
        $user = (new User())->setEmail('user@example.com')->addWatchlist(new Watchlist());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $persistProcessor = $this->createMock(ProcessorInterface::class);
        $persistProcessor->expects($this->once())->method('process');

        $processor = new WatchlistUpdateProcessor(
            $security,
            new ParameterBag([
                'limited_features' => true,
                'limit_max_watchlist' => 1,
                'limit_max_watchlist_domains' => 1,
                'limit_max_watchlist_webhooks' => 1,
            ]),
            $persistProcessor,
            new NullLogger(),
            new ChatNotificationService(new MockHttpClient(), new NullLogger()),
            new Container(),
        );

        // An existing Watchlist can still be edited when the limit is reached
        $processor->process(new Watchlist(), new Put(), ['token' => $user->getWatchlists()->first()->getToken()]);

        $this->expectException(AccessDeniedHttpException::class);
        $processor->process(new Watchlist(), new Post());
    }

    public static function disabledProvider(): array
    {
        return ['own connector' => [true], 'connector of someone else' => [false]];
    }

    #[DataProvider('disabledProvider')]
    public function testWatchlistCanAlwaysBeDisabled(bool $ownConnector): void
    {
        $connector = (new Connector())->setProvider(ConnectorProvider::GANDI);
        $user = (new User())->setEmail('user@example.com');
        if ($ownConnector) {
            $user->addConnector($connector);
        }
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $persistProcessor = $this->createMock(ProcessorInterface::class);
        $persistProcessor->expects($this->exactly($ownConnector ? 1 : 0))->method('process');

        $processor = new WatchlistUpdateProcessor(
            $security,
            new ParameterBag(['limited_features' => false]),
            $persistProcessor,
            new NullLogger(),
            new ChatNotificationService(new MockHttpClient(), new NullLogger()),
            new Container(), // The provider is not available
        );
        $watchlist = (new Watchlist())
            ->setEnabled(false)
            ->setWebhookDsn(['ntfy://169.254.169.254:80/topic?secureHttp=off'])
            ->addDomain((new Domain())->setLdhName('example.com')->setDeleted(true))
            ->setConnector($connector);

        if (!$ownConnector) {
            $this->expectException(AccessDeniedHttpException::class);
        }
        $processor->process($watchlist, new Patch(), ['token' => $watchlist->getToken()]);
    }
}
