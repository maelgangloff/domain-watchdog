<?php

namespace App\Service;

use App\Config\WebhookScheme;
use App\Entity\Watchlist;
use App\Exception\UnsupportedDsnSchemeException;
use App\Notifier\DomainWatchdogNotification;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Notifier\Exception\TransportExceptionInterface;
use Symfony\Component\Notifier\Recipient\NoRecipient;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\HttpClient\HttpClientInterface;

readonly class ChatNotificationService
{
    public function __construct(
        private ?HttpClientInterface $httpClient = null,
    ) {
    }

    /**
     * @throws UnsupportedDsnSchemeException
     * @throws TransportExceptionInterface
     */
    public function sendChatNotification(Watchlist $watchlist, DomainWatchdogNotification $notification): void
    {
        $webhookDsn = $watchlist->getWebhookDsn();

        if (empty($webhookDsn)) {
            return;
        }

        $safeClient = new NoPrivateNetworkHttpClient($this->httpClient ?? HttpClient::create());

        foreach ($webhookDsn as $dsnString) {
            $dsn = new Dsn($dsnString);

            $scheme = $dsn->getScheme();
            $webhookScheme = WebhookScheme::tryFrom($scheme);

            if (null === $webhookScheme) {
                throw new UnsupportedDsnSchemeException($scheme);
            }

            $transportFactoryClass = $webhookScheme->getChatTransportFactory();
            /** @var AbstractTransportFactory $transportFactory */
            $transportFactory = new $transportFactoryClass(null, $safeClient);

            $push = $notification->asPushMessage(new NoRecipient());
            $chat = $notification->asChatMessage(new NoRecipient(), $webhookScheme->value);

            $factory = $transportFactory->create($dsn);

            // Some Symfony Notifier 7.3 bridge factories (e.g. ntfy and zulip) do not
            // forward the factory HTTP client to the transport it creates, which then
            // builds an unrestricted client lazily; enforce the restricted one here.
            (new \ReflectionProperty(AbstractTransport::class, 'client'))->setValue($factory, $safeClient);

            if ($factory->supports($push)) {
                $factory->send($push);
            } elseif ($factory->supports($chat)) {
                $factory->send($chat);
            } else {
                throw new \InvalidArgumentException('Unsupported message type');
            }
        }
    }
}
