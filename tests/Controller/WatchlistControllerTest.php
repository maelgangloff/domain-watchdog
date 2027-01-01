<?php

namespace App\Tests\Controller;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Entity\Watchlist;
use App\Factory\UserFactory;
use App\Tests\AuthenticatedUserTrait;
use App\Tests\Service\RDAPServiceTest;
use App\Tests\State\WatchlistUpdateProcessorTest;
use PHPUnit\Framework\Attributes\DependsExternal;
use Zenstruck\Foundry\Test\Factories;

final class WatchlistControllerTest extends ApiTestCase
{
    use Factories;
    use AuthenticatedUserTrait;

    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testGetWatchlistCollection(): void
    {
        $client = WatchlistUpdateProcessorTest::createUserAndWatchlist();

        $response = $client->request('GET', '/api/watchlists');

        $this->assertResponseIsSuccessful();
        $this->assertMatchesResourceCollectionJsonSchema(Watchlist::class);

        $data = $response->toArray();
        $this->assertArrayHasKey('hydra:member', $data);
        $this->assertCount(1, $data['hydra:member']);
    }

    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testGetTrackedDomains()
    {
        $client = WatchlistUpdateProcessorTest::createUserAndWatchlist(null, ['/api/domains/example.org']);
        $response = $client->request('GET', '/api/tracked');

        $this->assertResponseIsSuccessful();

        $data = $response->toArray();
        $this->assertArrayHasKey('hydra:member', $data);
        $this->assertCount(1, $data['hydra:member']);
    }

    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testGetWatchlistFeeds()
    {
        $client = WatchlistUpdateProcessorTest::createUserAndWatchlist();

        $response = $client->request('GET', '/api/watchlists');
        $token = $response->toArray()['hydra:member'][0]['token'];

        $client->request('GET', '/api/watchlists/'.$token.'/calendar');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'text/calendar; charset=utf-8');

        $client->request('GET', '/api/watchlists/'.$token.'/rss/events');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/atom+xml; charset=utf-8');

        $client->request('GET', '/api/watchlists/'.$token.'/rss/status');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/atom+xml; charset=utf-8');
    }

    /**
     * The parent of "com" is the root TLD, whose identifier is ".".
     */
    #[DependsExternal(RDAPServiceTest::class, 'testUpdateRdapServers')]
    public function testRootTldIsSerialized(): void
    {
        $client = WatchlistUpdateProcessorTest::createUserAndWatchlist(null, ['/api/domains/com']);
        $this->assertResponseStatusCodeSame(201);

        $data = $client->request('GET', '/api/domains/com')->toArray();
        $this->assertSame('/api/tld/%2E', $data['tld']['@id']);
        $this->assertSame('.', $data['tld']['tld']);

        foreach (['/api/watchlists', '/api/tracked'] as $url) {
            $data = $client->request('GET', $url)->toArray();
            $this->assertCount(1, $data['hydra:member']);
        }

        $data = $client->request('GET', '/api/tld?type=root')->toArray();
        $this->assertSame('/api/tld/%2E', $data['hydra:member'][0]['@id']);
    }

    public function testUnknownWebhookSchemeIsABadRequest(): void
    {
        $client = self::createClientWithCredentials(self::getToken(UserFactory::createOne()));
        $response = $client->request('POST', '/api/watchlists', ['json' => [
            'domains' => [],
            'trackedEvents' => ['last changed'],
            'trackedEppStatus' => [],
            'dsn' => ['foo://bar'],
            'enabled' => true,
        ]]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('(foo) is not supported', $response->toArray(false)['detail']);
    }
}
