<?php

namespace App\Tests\MessageHandler;

use App\Config\ConnectorProvider;
use App\Entity\Connector;
use App\Entity\Domain;
use App\Entity\User;
use App\Entity\Watchlist;
use App\Message\OrderDomain;
use App\Message\ProcessWatchlist;
use App\Message\UpdateDomain;
use App\MessageHandler\ProcessWatchlistHandler;
use App\Repository\DomainRepository;
use App\Repository\WatchlistRepository;
use App\Service\Provider\EppClientProvider;
use App\Service\RDAPService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\TraceableMessageBus;

final class ProcessWatchlistHandlerTest extends TestCase
{
    public function testEppWatchlistIsUpdatedAndOrdered(): void
    {
        $watchlist = (new Watchlist())
            ->setUser(new User())
            ->addDomain((new Domain())->setLdhName('taken.com'))
            ->addDomain((new Domain())->setLdhName('free.com'))
            ->setConnector((new Connector())->setProvider(ConnectorProvider::EPP)->setAuthData(['owner' => 'of this Watchlist']));

        $repository = $this->createStub(WatchlistRepository::class);
        $repository->method('findOneBy')->willReturn($watchlist);
        $domainRepository = $this->createStub(DomainRepository::class);
        $domainRepository->method('getWatchlistDomains')->willReturn($watchlist->getDomains()->toArray());
        $rdapService = $this->createStub(RDAPService::class);
        $rdapService->method('isToBeUpdated')->willReturn(true);

        $calls = [];
        $provider = $this->createMock(EppClientProvider::class);
        $provider->expects($this->once())->method('authenticate')->with(['owner' => 'of this Watchlist'])
            ->willReturnCallback(function (array $authData) use (&$calls) {
                $calls[] = 'authenticate';

                return $authData;
            });
        $provider->expects($this->once())->method('checkDomains')->with('taken.com', 'free.com')
            ->willReturnCallback(function () use (&$calls) {
                $calls[] = 'checkDomains';

                return ['free.com', 'not-in-the-watchlist.com'];
            });
        $container = new Container();
        $container->set(EppClientProvider::class, $provider);

        $bus = new TraceableMessageBus(new MessageBus());
        (new ProcessWatchlistHandler($rdapService, $bus, $repository, $domainRepository, new NullLogger(), $container))(new ProcessWatchlist($watchlist->getToken()));

        $this->assertSame(['authenticate', 'checkDomains'], $calls);
        $messages = array_column($bus->getDispatchedMessages(), 'message');
        $this->assertCount(3, $messages);
        $this->assertCount(2, array_filter($messages, fn ($m) => $m instanceof UpdateDomain));
        $this->assertInstanceOf(OrderDomain::class, $messages[2]);
        $this->assertSame('free.com', $messages[2]->ldhName);
        $this->assertTrue($messages[2]->confirmedAvailable);
    }

    public static function noOrderProvider(): array
    {
        return ['no domain name' => [[], 0], 'provider not available' => [['example.com'], 1]];
    }

    /**
     * A failure must not reach Messenger, it would be stored every 5 minutes.
     */
    #[DataProvider('noOrderProvider')]
    public function testEppCheckFailureIsNotRetried(array $domains, int $checks): void
    {
        $watchlist = (new Watchlist())
            ->setUser(new User())
            ->setConnector((new Connector())->setProvider(ConnectorProvider::EPP));
        $repository = $this->createStub(WatchlistRepository::class);
        $repository->method('findOneBy')->willReturn($watchlist);
        $domainRepository = $this->createStub(DomainRepository::class);
        $domainRepository->method('getWatchlistDomains')->willReturn(array_map(fn (string $d) => (new Domain())->setLdhName($d), $domains));

        $provider = $this->createMock(EppClientProvider::class);
        $provider->expects($this->exactly($checks))->method('authenticate')->willThrowException(new \RuntimeException('Wrong password'));
        $container = new Container();
        $container->set(EppClientProvider::class, $provider);

        $bus = new TraceableMessageBus(new MessageBus());
        (new ProcessWatchlistHandler($this->createStub(RDAPService::class), $bus, $repository, $domainRepository, new NullLogger(), $container))(new ProcessWatchlist($watchlist->getToken()));

        $this->assertSame([], $bus->getDispatchedMessages());
    }
}
