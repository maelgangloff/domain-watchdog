<?php

namespace App\MessageHandler;

use App\Message\ValidateConnectorCredentials;
use App\Notifier\ValidateConnectorCredentialsErrorNotification;
use App\Repository\ConnectorRepository;
use App\Service\Provider\AbstractProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Mime\Address;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Serializer\Exception\ExceptionInterface;

#[AsMessageHandler]
final readonly class ValidateConnectorCredentialsHandler
{
    public function __construct(
        private ConnectorRepository $connectorRepository,
        #[Autowire(service: 'service_container')]
        private ContainerInterface $locator,
        private MailerInterface $mailer,
        private MessageBusInterface $bus,
        private string $mailerSenderEmail,
        private string $mailerSenderName,
    ) {
    }

    /**
     * @throws TransportExceptionInterface
     * @throws ExceptionInterface
     * @throws MessengerExceptionInterface
     */
    public function __invoke(ValidateConnectorCredentials $message): void
    {
        if (null === $message->connectorId) {
            // One message per connector, with the lowest priority: a slow provider must not delay the other messages
            foreach ($this->connectorRepository->findAll() as $connector) {
                $this->bus->dispatch(new ValidateConnectorCredentials($connector->getId()), [
                    new TransportNamesStamp('rdap_low'),
                ]);
            }

            return;
        }

        $connector = $this->connectorRepository->find($message->connectorId);

        // The connector may have been removed since the message was sent
        if (null === $connector) {
            return;
        }

        $provider = $connector->getProvider();

        try {
            if (null === $provider) {
                throw new \Exception('Provider not found');
            }

            /** @var AbstractProvider $providerClient */
            $providerClient = $this->locator->get($provider->getConnectorProvider());
            $providerClient->authenticate($connector->getAuthData());
        } catch (\Throwable) {
            $email = $connector->getUser()->getEmail();
            $this->mailer->send(
                (new ValidateConnectorCredentialsErrorNotification(new Address($this->mailerSenderEmail, $this->mailerSenderName), $connector))
                    ->asEmailMessage(new Recipient($email))->getMessage()
            );
        }
    }
}
