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
        yield 'mattermost loopback' => ['mattermost://token@127.0.0.1:8065/hooks/abc?channel=test'];
        yield 'rocketchat loopback' => ['rocketchat://token@127.0.0.1:3000?channel=test'];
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
