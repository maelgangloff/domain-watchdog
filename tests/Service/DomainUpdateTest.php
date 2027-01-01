<?php

namespace App\Tests\Service;

use App\Config\ConnectorProvider;
use App\Entity\Connector;
use App\Entity\Domain;
use App\Entity\DomainEntity;
use App\Entity\Tld;
use App\Entity\User;
use App\Entity\Watchlist;
use App\Exception\DomainNotFoundException;
use App\Factory\UserFactory;
use App\Message\DetectDomainChange;
use App\Message\OrderDomain;
use App\Service\OfficialDataService;
use App\Service\RDAPService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DependsExternal;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Uid\UuidV4;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Zenstruck\Foundry\Test\Factories;

final class DomainUpdateTest extends KernelTestCase
{
    use Factories;

    public static function deletedResponseProvider(): array
    {
        return [
            '404' => [new MockResponse('', ['http_code' => 404])],
            'free status' => [new MockResponse('{"status": ["free"]}')],
        ];
    }

    #[DataProvider('deletedResponseProvider')]
    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testDeletionReachesEveryWatchlist(MockResponse $response): void
    {
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient($response));
        $domain = $this->createDomain();
        $updatedAt = $domain->getUpdatedAt();
        $withoutConnector = $this->createWatchlist($domain, false);
        $withConnector = $this->createWatchlist($domain, true);
        $this->em()->refresh($domain);

        $bus = self::getContainer()->get('messenger.bus.default');
        $bus->reset();

        try {
            self::getContainer()->get(RDAPService::class)->registerDomain($domain->getLdhName());
            $this->fail('The domain name should not be found');
        } catch (DomainNotFoundException) {
        }

        $this->assertTrue($domain->getDeleted());
        $messages = array_column($bus->getDispatchedMessages(), 'message');
        $alerts = array_filter($messages, fn ($m) => $m instanceof DetectDomainChange && $m->deleted);
        $orders = array_values(array_filter($messages, fn ($m) => $m instanceof OrderDomain));
        $this->assertEqualsCanonicalizing(
            [$withoutConnector->getToken(), $withConnector->getToken()],
            array_column($alerts, 'watchlistToken')
        );
        $this->assertSame([$withConnector->getToken()], array_column($orders, 'watchlistToken'));
        $this->assertSame($updatedAt->getTimestamp(), $orders[0]->updatedAt->getTimestamp());
    }

    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testFailedUpdateIsRolledBack(): void
    {
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(new MockResponse(json_encode([
            'status' => ['active'],
            'events' => [['eventAction' => 'registration', 'eventDate' => 'not a date']],
        ]))));
        $domain = $this->createDomain();

        try {
            self::getContainer()->get(RDAPService::class)->registerDomain($domain->getLdhName());
            $this->fail('The date should have been rejected');
        } catch (\DateMalformedStringException) {
        }

        $this->assertFalse($this->em()->getConnection()->isTransactionActive());
    }

    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testContactsAreUpdated(): void
    {
        $id = (new UuidV4())->toString();
        $address = ['', '', '1 rue de la Paix', 'Paris', '', '75002', 'FR'];
        $contact = fn (string $handle, string $role, string $name, array $address) => [
            'handle' => $handle.$id,
            'roles' => [$role],
            'vcardArray' => ['vcard', [
                ['version', new \stdClass(), 'text', '4.0'],
                ['fn', new \stdClass(), 'text', $name],
                ['tel', new \stdClass(), 'text', '1'],
                ['tel', new \stdClass(), 'text', '2'],
                ['adr', ['type' => 'home', 'cc' => 'FR'], 'text', $address],
            ]],
            'events' => [['eventAction' => 'registration', 'eventDate' => '2020-01-01T00:00:00Z']],
        ];
        $response = fn (string $name, array $address) => new MockResponse(json_encode([
            'status' => ['active'],
            'secureDNS' => ['dsData' => [['keyTag' => 1, 'algorithm' => 9999, 'digest' => 'AA', 'digestType' => 2]]],
            'entities' => [$contact('A', 'registrant', $name, $address), $contact('B', 'technical', 'Tech', $address)],
        ]));
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient([
            $response('Old', $address),
            $response('New', $address),
            $response('', array_fill(0, 7, '')),
            $response('REDACTED FOR PRIVACY', ['', '', 'REDACTED', '', '', '', '']),
        ]));
        $rdapService = self::getContainer()->get(RDAPService::class);

        $ldhName = $id.'.com';
        // The current name comes first, then the previous ones. Masked values are ignored.
        foreach ([['Old'], ['New', 'Old'], ['New', 'Old'], ['New', 'Old']] as $expected) {
            $rdapService->registerDomain($ldhName);
            $this->em()->clear();

            $domain = $this->em()->getRepository(Domain::class)->find($ldhName);
            $this->assertCount(2, $domain->getDomainEntities());
            /** @var DomainEntity $domainEntity */
            foreach ($domain->getDomainEntities() as $domainEntity) {
                $entity = $domainEntity->getEntity();
                $this->assertCount(1, $entity->getEvents(), 'Both contacts have an event at the same date');

                $card = $entity->getJCard()[1];
                $values = fn (string $name) => array_column(array_filter($card, fn (array $prop) => $prop[0] === $name), 3);
                $this->assertSame(['1', '2'], $values('tel'));
                $this->assertSame([$address], $values('adr'));
                $this->assertSame($entity->getHandle() === 'A'.$id ? $expected : ['Tech'], $values('fn'));
                $this->assertSame(strtoupper($values('fn')[0]), $entity->getJCardFn());
            }
        }
    }

    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testIncompleteTldListIsRejected(): void
    {
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(new MockResponse("# Version 1\nCOM\n")));

        try {
            self::getContainer()->get(OfficialDataService::class)->updateTldListIANA();
            $this->fail('The list should have been rejected');
        } catch (\UnexpectedValueException) {
        }

        $this->assertNotNull($this->em()->getRepository(Tld::class)->findOneBy(['tld' => 'fr', 'deletedAt' => null]));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function createDomain(): Domain
    {
        $domain = (new Domain())
            ->setLdhName((new UuidV4())->toString().'.com')
            ->setTld($this->em()->getReference(Tld::class, 'com'));
        $domain->setUpdatedAt(new \DateTimeImmutable('-1 day'));
        $this->em()->persist($domain);
        $this->em()->flush();

        return $domain;
    }

    private function createWatchlist(Domain $domain, bool $withConnector): Watchlist
    {
        $user = $this->em()->find(User::class, UserFactory::createOne()->getId());
        $watchlist = (new Watchlist())->setUser($user)->addDomain($domain)->setTrackedEvents(['expiration'])->setEnabled(true);

        if ($withConnector) {
            $connector = (new Connector())->setUser($user)->setProvider(ConnectorProvider::GANDI)->setCreatedAt(new \DateTimeImmutable());
            $this->em()->persist($connector);
            $watchlist->setConnector($connector);
        }

        $this->em()->persist($watchlist);
        $this->em()->flush();

        return $watchlist;
    }

    /**
     * If the queue is not available, the deletion must be detected again at the next update.
     */
    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testDeletionIsRolledBackWhenMessagesCannotBeSent(): void
    {
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(new MockResponse('', ['http_code' => 404])));
        $queue = $this->createStub(TransportInterface::class);
        $queue->method('send')->willThrowException(new TransportException('The queue is not available'));
        self::getContainer()->set('messenger.transport.async', $queue);

        $domain = $this->createDomain();
        $watchlist = $this->createWatchlist($domain, true);
        $this->em()->refresh($domain);

        try {
            self::getContainer()->get(RDAPService::class)->registerDomain($domain->getLdhName());
            $this->fail('The messages should not be sent');
        } catch (TransportException) {
        }

        self::ensureKernelShutdown();
        $this->assertFalse($this->em()->find(Domain::class, $domain->getLdhName())->getDeleted());
        $this->assertSame(0, $this->countQueuedOrders($watchlist));
    }

    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testOrderIsSavedWithTheDeletion(): void
    {
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(new MockResponse('', ['http_code' => 404])));
        $domain = $this->createDomain();
        $watchlist = $this->createWatchlist($domain, true);
        $this->em()->refresh($domain);

        try {
            self::getContainer()->get(RDAPService::class)->registerDomain($domain->getLdhName());
            $this->fail('The domain name should not be found');
        } catch (DomainNotFoundException) {
        }

        $this->assertSame(1, $this->countQueuedOrders($watchlist));
    }

    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testEventSentTwiceIsSavedOnce(): void
    {
        $event = ['eventAction' => 'registration', 'eventDate' => '2020-01-01T00:00:00Z'];
        $response = fn () => new MockResponse(json_encode(['status' => ['active'], 'events' => [$event, $event]]));
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient([$response(), $response()]));
        $ldhName = $this->createDomain()->getLdhName();

        for ($i = 0; $i < 2; ++$i) {
            self::getContainer()->get(RDAPService::class)->registerDomain($ldhName);
            $this->em()->clear();
            $this->assertCount(1, $this->em()->find(Domain::class, $ldhName)->getEvents());
        }
    }

    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testCommandNotifiesForNewDomain(): void
    {
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(new MockResponse('{"status": ["active"]}')));
        $tester = new CommandTester((new Application(self::$kernel))->find('app:register-domain'));

        $this->assertSame(0, $tester->execute(['domain' => (new UuidV4())->toString().'.com', '--notif' => true]), $tester->getDisplay());
    }

    private function countQueuedOrders(Watchlist $watchlist): int
    {
        return (int) $this->em()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'order' AND body LIKE ?",
            ['%'.$watchlist->getToken().'%']
        );
    }
}
