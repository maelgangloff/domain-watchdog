<?php

namespace App\Service;

use App\Config\WebhookScheme;
use App\Entity\Watchlist;
use App\Exception\UnsupportedDsnSchemeException;
use App\Notifier\DomainWatchdogNotification;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Notifier\Bridge\Engagespot\EngagespotOptions;
use Symfony\Component\Notifier\Bridge\Zulip\ZulipOptions;
use Symfony\Component\Notifier\Exception\TransportExceptionInterface;
use Symfony\Component\Notifier\Recipient\NoRecipient;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\HttpClient\HttpClientInterface;

readonly class ChatNotificationService
{
    private const string DEFAULT_ZULIP_TOPIC = 'Domain Watchdog';

    public function __construct(
        private ?HttpClientInterface $httpClient = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * To be used by background tasks: a webhook that is unreachable, forbidden or misconfigured must neither
     * interrupt the task nor cause it to be retried (a domain could be ordered twice, emails sent again).
     *
     * @return bool whether the notification has been sent to all the webhooks
     */
    public function trySendChatNotification(Watchlist $watchlist, DomainWatchdogNotification $notification): bool
    {
        try {
            $this->sendChatNotification($watchlist, $notification);
        } catch (\Exception) {
            // Each failure has already been logged
            return false;
        }

        return true;
    }

    /**
     * A failing webhook does not prevent the notification from being sent to the following ones:
     * the first exception is thrown once all the webhooks have been tried.
     *
     * @throws UnsupportedDsnSchemeException
     * @throws TransportExceptionInterface
     */
    public function sendChatNotification(Watchlist $watchlist, DomainWatchdogNotification $notification): void
    {
        $webhookDsn = $watchlist->getWebhookDsn();

        if (empty($webhookDsn)) {
            return;
        }

        $safeClient = new NoPrivateNetworkHttpClient(
            $this->httpClient ?? HttpClient::create(),
            PublicHostResolver::FORBIDDEN_SUBNETS,
        );

        $firstException = null;

        foreach ($webhookDsn as $dsnString) {
            try {
                $this->sendToWebhook($dsnString, $notification, $safeClient);
            } catch (\Exception $exception) {
                $this->logger->warning('Unable to send a notification to a webhook of this Watchlist', [
                    'watchlist' => $watchlist->getToken(),
                    'exception' => $exception,
                ]);

                $firstException ??= $exception;
            }
        }

        if (null !== $firstException) {
            throw $firstException;
        }
    }

    /**
     * @throws UnsupportedDsnSchemeException
     * @throws TransportExceptionInterface
     */
    private function sendToWebhook(string $dsnString, DomainWatchdogNotification $notification, HttpClientInterface $safeClient): void
    {
        $dsn = new Dsn($dsnString);

        $scheme = $dsn->getScheme();
        $webhookScheme = WebhookScheme::tryFrom($scheme);

        if (null === $webhookScheme) {
            throw UnsupportedDsnSchemeException::fromScheme($scheme);
        }

        $transportFactoryClass = $webhookScheme->getChatTransportFactory();
        /** @var AbstractTransportFactory $transportFactory */
        $transportFactory = new $transportFactoryClass(null, $safeClient);

        $push = $notification->asPushMessage(new NoRecipient());
        $chat = $notification->asChatMessage(new NoRecipient(), $webhookScheme->value);

        // These transports reject the messages that do not have the following options
        if (WebhookScheme::ZULIP === $webhookScheme) {
            $chat->options(new ZulipOptions($dsn->getOption('topic', self::DEFAULT_ZULIP_TOPIC)));
        } elseif (WebhookScheme::ENGAGESPOT === $webhookScheme) {
            $push->options(new EngagespotOptions([
                'to' => null,
                'identifiers' => explode(',', $dsn->getRequiredOption('to')),
            ]));
        }

        $factory = $transportFactory->create($dsn);

        if ($factory->supports($push)) {
            $factory->send($push);
        } elseif ($factory->supports($chat)) {
            $factory->send($chat);
        } else {
            throw new \InvalidArgumentException('Unsupported message type');
        }
    }
}
