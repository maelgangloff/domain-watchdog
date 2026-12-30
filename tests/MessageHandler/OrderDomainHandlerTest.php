<?php

namespace App\Tests\MessageHandler;

use App\Config\ConnectorProvider;
use App\Entity\Connector;
use App\Entity\Domain;
use App\Entity\DomainPurchaseSuccess;
use App\Entity\User;
use App\Entity\Watchlist;
use App\Message\OrderDomain;
use App\MessageHandler\OrderDomainHandler;
use App\Repository\DomainPurchaseSuccessRepository;
use App\Repository\DomainRepository;
use App\Repository\WatchlistRepository;
use App\Service\ChatNotificationService;
use App\Service\InfluxdbService;
use App\Service\Provider\GandiProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;

final class OrderDomainHandlerTest extends TestCase
{
    public static function noOrderProvider(): array
    {
        return [
            'disabled Watchlist' => [false, true, false, false],
            'domain name still registered' => [true, false, false, false],
            'already purchased' => [true, true, false, true],
        ];
    }

    #[DataProvider('noOrderProvider')]
    public function testDoesNotOrder(bool $enabled, bool $deleted, bool $confirmedAvailable, bool $purchased): void
    {
        $provider = $this->createMock(GandiProvider::class);
        $provider->expects($this->never())->method('orderDomain');

        $this->handle($provider, $enabled, $deleted, $confirmedAvailable, $purchased);
    }

    public function testOrdersWhenProviderConfirmedAvailability(): void
    {
        $provider = $this->createMock(GandiProvider::class);
        $provider->expects($this->once())->method('orderDomain');

        $this->handle($provider, true, false, true, false);
    }

    public function testFailureAfterPurchaseIsNotRetried(): void
    {
        $provider = $this->createMock(GandiProvider::class);
        $provider->expects($this->once())->method('orderDomain');

        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())->method('send')->willThrowException(new TransportException());
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist')->with($this->isInstanceOf(DomainPurchaseSuccess::class));

        // No exception must reach Messenger, it would run the message again
        $this->handle($provider, true, true, false, false, $mailer, $em);
    }

    public function testFailedPurchaseIsRetried(): void
    {
        $provider = $this->createStub(GandiProvider::class);
        $provider->method('orderDomain')->willThrowException(new \RuntimeException('Refused by the registrar'));

        $this->expectExceptionMessage('Refused by the registrar');
        $this->handle($provider, true, true, false, false);
    }

    private function handle(
        GandiProvider $provider,
        bool $enabled,
        bool $deleted,
        bool $confirmedAvailable,
        bool $purchased,
        ?MailerInterface $mailer = null,
        ?EntityManagerInterface $em = null,
    ): void {
        $user = (new User())->setEmail('user@example.com');
        $domain = (new Domain())->setLdhName('example.com')->setDeleted($deleted);
        $watchlist = (new Watchlist())
            ->setUser($user)
            ->setEnabled($enabled)
            ->setConnector((new Connector())->setUser($user)->setProvider(ConnectorProvider::GANDI));

        $watchlistRepository = $this->createStub(WatchlistRepository::class);
        $watchlistRepository->method('findOneBy')->willReturn($watchlist);
        $domainRepository = $this->createStub(DomainRepository::class);
        $domainRepository->method('findOneBy')->willReturn($domain);
        $purchaseRepository = $this->createStub(DomainPurchaseSuccessRepository::class);
        $purchaseRepository->method('findOneBy')->willReturn($purchased ? new DomainPurchaseSuccess() : null);

        $container = new Container();
        $container->set(GandiProvider::class, $provider);

        $handler = new OrderDomainHandler(
            'sender@example.com',
            'Domain Watchdog',
            $watchlistRepository,
            $domainRepository,
            $this->createStub(KernelInterface::class),
            $mailer ?? $this->createStub(MailerInterface::class),
            new NullLogger(),
            new ChatNotificationService(new MockHttpClient(), new NullLogger()),
            (new \ReflectionClass(InfluxdbService::class))->newInstanceWithoutConstructor(),
            $container,
            false,
            $em ?? $this->createStub(EntityManagerInterface::class),
            new LockFactory(new InMemoryStore()),
            $purchaseRepository,
        );

        $handler(new OrderDomain($watchlist->getToken(), 'example.com', new \DateTimeImmutable(), $confirmedAvailable));
    }
}
