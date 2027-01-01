<?php

namespace App\Tests\MessageHandler;

use App\Config\ConnectorProvider;
use App\Config\TldType;
use App\Entity\Connector;
use App\Entity\Domain;
use App\Entity\DomainEvent;
use App\Entity\DomainPurchaseFailure;
use App\Entity\DomainPurchaseSuccess;
use App\Entity\RdapServer;
use App\Entity\Tld;
use App\Entity\User;
use App\Entity\Watchlist;
use App\EventListener\OrderDomainFailureListener;
use App\Factory\UserFactory;
use App\Message\DetectDomainChange;
use App\Message\OrderDomain;
use App\MessageHandler\DetectDomainChangeHandler;
use App\Service\RDAPService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Uid\UuidV4;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Zenstruck\Foundry\Test\Factories;

final class DetectDomainChangeHandlerTest extends KernelTestCase
{
    use Factories;

    public static function eventProvider(): array
    {
        $at = fn (string $modifier, string $timezone = 'UTC') => (new \DateTimeImmutable($modifier))->setTimezone(new \DateTimeZone($timezone));

        // The domain name was last updated one day ago: [event already stored, event in the RDAP response, number of alerts]
        return [
            'published late by the registry' => [null, $at('-2 days'), 1],
            'since the last update, with an offset' => [null, $at('-20 hours', '-05:00'), 1],
            'already known' => [$at('-2 days'), $at('-2 days'), 0],
            'date reached since the last update' => [$at('-2 hours'), $at('-2 hours'), 1],
            'removed by the registry' => [$at('-2 hours'), null, 0],
            'future' => [null, $at('+1 year'), 0],
            // Doctrine writes the local time of the date, as it was done before the conversion to UTC
            'stored before the conversion to UTC' => [$at('-2 days', '-05:00'), $at('-2 days', '-05:00'), 0],
        ];
    }

    #[DataProvider('eventProvider')]
    public function testEventAlerts(?\DateTimeImmutable $stored, ?\DateTimeImmutable $received, int $alerts): void
    {
        $watchlist = $this->createWatchlist();
        $domain = $watchlist->getDomains()->first();

        if (null !== $stored) {
            $domain->addEvent((new DomainEvent())->setAction('transfer')->setDate($stored));
            $this->em()->flush();
        }
        $this->em()->clear();

        $this->updateAndDetect($watchlist, null === $received ? [] : [['eventAction' => 'transfer', 'eventDate' => $received->format(\DATE_ATOM)]]);

        $this->assertQueuedEmailCount($alerts);

        $this->em()->clear();
        $events = $this->em()->getRepository(DomainEvent::class)->findBy(['domain' => $domain->getLdhName()]);
        $this->assertCount(1, $events);
        if (null !== $received) {
            $this->assertSame($received->getTimestamp(), $events[0]->getDate()->getTimestamp());
        }
    }

    public static function purchaseProvider(): array
    {
        return ['bought by the user' => [true, 0], 'bought by someone else' => [false, 1]];
    }

    #[DataProvider('purchaseProvider')]
    public function testRegistrationAfterDeletion(bool $purchased, int $failures): void
    {
        $watchlist = $this->createWatchlist();
        $domain = $watchlist->getDomains()->first();

        if ($purchased) {
            $this->em()->persist((new DomainPurchaseSuccess())
                ->setDomain($domain)
                ->setConnector($watchlist->getConnector())
                ->setConnectorProvider(ConnectorProvider::GANDI)
                ->setUser($watchlist->getUser())
                ->setDomainOrderedAt(new \DateTimeImmutable('-2 hours'))
                ->setDomainDeletedAt(new \DateTimeImmutable('-3 hours'))
                ->setDomainUpdatedAt(new \DateTimeImmutable('-1 day')));
            $this->em()->flush();
        }
        $this->em()->clear();

        $this->updateAndDetect($watchlist, [['eventAction' => 'registration', 'eventDate' => (new \DateTimeImmutable('-2 hours'))->format(\DATE_ATOM)]]);

        $this->assertSame($failures, $this->em()->getRepository(DomainPurchaseFailure::class)->count(['domain' => $domain->getLdhName()]));
    }

    public function testPurchaseFailureIsReportedOnce(): void
    {
        $watchlist = $this->createWatchlist();
        $domain = $watchlist->getDomains()->first();
        $criteria = ['domain' => $domain, 'connector' => $watchlist->getConnector(), 'domainUpdatedAt' => $domain->getUpdatedAt()];
        $listener = self::getContainer()->get(OrderDomainFailureListener::class);
        $event = fn () => new WorkerMessageFailedEvent(
            new Envelope(new OrderDomain($watchlist->getToken(), $domain->getLdhName(), $domain->getUpdatedAt())),
            'async',
            new \RuntimeException('Refused by the registrar')
        );

        $retried = $event();
        $retried->setForRetry();
        $listener($retried);
        $this->assertQueuedEmailCount(0);

        $listener($event());
        $listener($event());
        $this->assertQueuedEmailCount(1);

        $this->assertSame(1, $this->em()->getRepository(DomainPurchaseFailure::class)->count($criteria));
        // OrderDomainHandler looks for a success before ordering: a failure must not prevent a new attempt
        $this->assertNull($this->em()->getRepository(DomainPurchaseSuccess::class)->findOneBy($criteria));
    }

    private function updateAndDetect(Watchlist $watchlist, array $rdapEvents): void
    {
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(new JsonMockResponse(['status' => [], 'events' => $rdapEvents])));

        $domain = $this->em()->find(Domain::class, $watchlist->getDomains()->first()->getLdhName());
        $message = new DetectDomainChange($watchlist->getToken(), $domain->getLdhName(), $domain->getUpdatedAt(), lastEventId: $domain->getLastEventId());

        self::getContainer()->get(RDAPService::class)->registerDomain($domain->getLdhName());
        self::getContainer()->get(DetectDomainChangeHandler::class)($message);
    }

    private function createWatchlist(): Watchlist
    {
        $user = $this->em()->find(User::class, UserFactory::createOne()->getId());
        $tld = (new Tld())->setTld('test-'.(new UuidV4())->toString())->setType(TldType::tTLD);
        $domain = (new Domain())->setLdhName('example.'.$tld->getTld())->setTld($tld);
        $domain->setUpdatedAt(new \DateTimeImmutable('-1 day'));
        $connector = (new Connector())->setUser($user)->setProvider(ConnectorProvider::GANDI)->setCreatedAt(new \DateTimeImmutable());
        $watchlist = (new Watchlist())->setUser($user)->addDomain($domain)->setConnector($connector)->setTrackedEvents(['transfer'])->setEnabled(true);

        $this->em()->persist($tld);
        $this->em()->persist((new RdapServer())->setTld($tld)->setUrl('https://rdap.example/')->setUpdatedAt(new \DateTimeImmutable()));
        $this->em()->persist($domain);
        $this->em()->persist($connector);
        $this->em()->persist($watchlist);
        $this->em()->flush();

        return $watchlist;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
