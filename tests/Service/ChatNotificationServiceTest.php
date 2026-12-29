<?php

namespace App\Tests\Service;

use App\Entity\Watchlist;
use App\Notifier\TestChatNotification;
use App\Service\ChatNotificationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class ChatNotificationServiceTest extends TestCase
{
    #[DataProvider('privateDsnProvider')]
    public function testPrivateWebhookDsnsAreBlockedBeforeAnyHttpRequest(string $dsn): void
    {
        $requestCount = 0;
        $mockClient = new MockHttpClient($this->recordingResponse($requestCount));

        try {
            $service = new ChatNotificationService($mockClient);
            $service->sendChatNotification((new Watchlist())->setWebhookDsn([$dsn]), new TestChatNotification());
        } catch (TransportExceptionInterface) {
            $this->assertSame(0, $requestCount, 'No HTTP request must be sent for a private/loopback webhook DSN: '.$dsn);

            return;
        }

        $this->fail('Expected a transport exception for private webhook DSN: '.$dsn);
    }

    #[DataProvider('publicDsnProvider')]
    public function testWebhookTransportsUseTheInjectedHttpClient(string $dsn): void
    {
        $requestCount = 0;
        $mockClient = new MockHttpClient($this->recordingResponse($requestCount));

        try {
            $service = new ChatNotificationService($mockClient);
            $service->sendChatNotification((new Watchlist())->setWebhookDsn([$dsn]), new TestChatNotification());
        } catch (\Throwable) {
            // Some bridges reject the mocked response body; the request itself has already been observed.
        }

        $this->assertGreaterThan(0, $requestCount, 'The webhook transport must use the injected HTTP client for DSN: '.$dsn);
    }

    public function testRedirectionsToPrivateHostsAreBlocked(): void
    {
        $mockClient = new MockHttpClient([
            new MockResponse('', ['http_code' => 307, 'response_headers' => ['Location: http://169.254.169.254/'], 'redirect_url' => 'http://169.254.169.254/']),
            new MockResponse('{"id":"1"}'),
        ]);
        $watchlist = (new Watchlist())->setWebhookDsn(['ntfy://1.1.1.1/test']);

        $this->assertFalse((new ChatNotificationService($mockClient))->trySendChatNotification($watchlist, new TestChatNotification()));
        $this->assertSame(1, $mockClient->getRequestsCount());
    }

    #[DataProvider('dsnWithOptionsProvider')]
    public function testDsnOptionsAreSentToTheWebhook(string $dsn, string $response, string $expectedBody): void
    {
        $mockResponse = new MockResponse($response);
        $watchlist = (new Watchlist())->setWebhookDsn([$dsn]);

        (new ChatNotificationService(new MockHttpClient($mockResponse)))->sendChatNotification($watchlist, new TestChatNotification());

        $this->assertStringContainsString($expectedBody, $mockResponse->getRequestOptions()['body']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function dsnWithOptionsProvider(): iterable
    {
        $zulip = 'zulip://email:token@1.1.1.1?channel=test';
        yield 'zulip default topic' => [$zulip, '{"id":"1"}', 'topic=Domain+Watchdog'];
        yield 'zulip custom topic' => [$zulip.'&topic=domains', '{"id":"1"}', 'topic=domains'];

        $engagespot = 'engagespot://key@1.1.1.1?campaign_name=test';
        yield 'engagespot recipient' => [$engagespot.'&to=user1', '{"status":"ok"}', '"identifiers":["user1"]'];
        yield 'engagespot recipients' => [$engagespot.'&to=user1,user2', '{"status":"ok"}', '"identifiers":["user1","user2"]'];
    }

    public function testBackgroundNotificationFailureIsNotFatal(): void
    {
        $service = new ChatNotificationService(new MockHttpClient(new MockResponse('{"id":"1"}')));

        $watchlist = (new Watchlist())->setWebhookDsn(['ntfy://10.0.0.1/test']);
        $this->assertFalse($service->trySendChatNotification($watchlist, new TestChatNotification()));

        $watchlist->setWebhookDsn(['ntfy://1.1.1.1/test']);
        $this->assertTrue($service->trySendChatNotification($watchlist, new TestChatNotification()));
    }

    #[DataProvider('failingDsnProvider')]
    public function testFailingWebhookDoesNotPreventTheFollowingOnes(string $failingDsn): void
    {
        $mockClient = new MockHttpClient(new MockResponse('{"id":"1"}'));
        $watchlist = (new Watchlist())->setWebhookDsn([$failingDsn, 'ntfy://1.1.1.1/test']);

        $this->assertFalse((new ChatNotificationService($mockClient))->trySendChatNotification($watchlist, new TestChatNotification()));
        $this->assertSame(1, $mockClient->getRequestsCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failingDsnProvider(): iterable
    {
        yield 'private host' => ['ntfy://10.0.0.1/test'];
        yield 'unsupported scheme' => ['unknown://1.1.1.1/test'];
        yield 'invalid DSN' => ['invalid'];
    }

    private function recordingResponse(int &$requestCount): callable
    {
        return static function () use (&$requestCount): MockResponse {
            ++$requestCount;

            return new MockResponse('{"id":"1","ok":true}', ['http_code' => 200]);
        };
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function privateDsnProvider(): iterable
    {
        yield 'ntfy loopback' => ['ntfy://127.0.0.1:8080/test?ssl=false'];
        yield 'ntfy cloud metadata' => ['ntfy://169.254.169.254/latest/meta-data/?ssl=false'];
        yield 'ntfy rfc1918' => ['ntfy://10.0.0.1:8080/test?ssl=false'];
        yield 'ntfy loopback ipv6' => ['ntfy://[::1]:8080/test?ssl=false'];
        yield 'ntfy plain http' => ['ntfy://127.0.0.1:8080/test?secureHttp=off'];
        yield 'ntfy carrier-grade nat' => ['ntfy://100.100.100.200/test'];
        yield 'ntfy ietf protocol assignments' => ['ntfy://192.0.0.192/latest/?ssl=false'];
        yield 'ntfy multicast' => ['ntfy://224.0.0.1/test'];
        yield 'ntfy multicast ipv6' => ['ntfy://[ff02::1]/test'];
        yield 'ntfy ipv4-mapped ipv6' => ['ntfy://[::ffff:127.0.0.1]/test'];
        yield 'ntfy localhost' => ['ntfy://localhost:8080/test'];
        yield 'discord loopback' => ['discord://token@127.0.0.1?webhook_id=1'];
        yield 'googlechat loopback' => ['googlechat://key:token@127.0.0.1/space'];
        yield 'microsoftteams loopback' => ['microsoftteams://127.0.0.1/webhook'];
        yield 'slack loopback' => ['slack://xoxb-token@127.0.0.1?channel=test'];
        yield 'telegram loopback' => ['telegram://1:token@127.0.0.1?channel=1'];
        yield 'pushover loopback' => ['pushover://user:token@127.0.0.1'];
        yield 'mattermost loopback' => ['mattermost://token@127.0.0.1:8065/hooks/abc?channel=test'];
        yield 'rocketchat loopback' => ['rocketchat://token@127.0.0.1:3000?channel=test'];
        yield 'zulip loopback' => ['zulip://email:token@127.0.0.1?channel=test'];
        yield 'engagespot loopback' => ['engagespot://key@127.0.0.1?campaign_name=test&to=user'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicDsnProvider(): iterable
    {
        yield 'ntfy custom public host' => ['ntfy://1.1.1.1:8080/test?ssl=false'];
        yield 'mattermost custom public host' => ['mattermost://token@1.1.1.1:8065/hooks/abc?channel=test'];
        yield 'rocketchat custom public host' => ['rocketchat://token@1.1.1.1:3000?channel=test'];
    }
}
