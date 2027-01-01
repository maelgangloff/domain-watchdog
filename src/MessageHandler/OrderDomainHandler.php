<?php

namespace App\MessageHandler;

use App\Entity\Domain;
use App\Entity\DomainPurchaseSuccess;
use App\Entity\Watchlist;
use App\EventListener\OrderDomainFailureListener;
use App\Message\OrderDomain;
use App\Notifier\DomainOrderNotification;
use App\Repository\DomainPurchaseSuccessRepository;
use App\Repository\DomainRepository;
use App\Repository\WatchlistRepository;
use App\Service\ChatNotificationService;
use App\Service\InfluxdbService;
use App\Service\Provider\AbstractProvider;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Notifier\Recipient\Recipient;

#[AsMessageHandler]
final readonly class OrderDomainHandler
{
    private Address $sender;

    public function __construct(
        string $mailerSenderEmail,
        string $mailerSenderName,
        private WatchlistRepository $watchlistRepository,
        private DomainRepository $domainRepository,
        private KernelInterface $kernel,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
        private ChatNotificationService $chatNotificationService,
        private InfluxdbService $influxdbService,
        #[Autowire(service: 'service_container')]
        private ContainerInterface $locator,
        #[Autowire(param: 'influxdb_enabled')]
        private bool $influxdbEnabled, private EntityManagerInterface $em,
        private LockFactory $lockFactory,
        private DomainPurchaseSuccessRepository $domainPurchaseSuccessRepository,
    ) {
        $this->sender = new Address($mailerSenderEmail, $mailerSenderName);
    }

    /**
     * @throws TransportExceptionInterface
     * @throws \Symfony\Component\Notifier\Exception\TransportExceptionInterface
     * @throws \Throwable
     */
    public function __invoke(OrderDomain $message): void
    {
        /** @var ?Watchlist $watchlist */
        $watchlist = $this->watchlistRepository->findOneBy(['token' => $message->watchlistToken]);

        // The Watchlist may have been removed or disabled since the message was sent
        if (!$watchlist?->isEnabled()) {
            return;
        }

        /** @var Domain $domain */
        $domain = $this->domainRepository->findOneBy(['ldhName' => $message->ldhName]);

        $connector = $watchlist->getConnector();

        /*
         * We make sure that the domain name is marked absent from WHOIS in the database before continuing,
         * unless the provider itself has just confirmed that it is available.
         * A connector must also be associated with the Watchlist to allow the purchase of the domain name.
         * Otherwise, we do nothing.
         */

        if (null === $connector || (!$domain->getDeleted() && !$message->confirmedAvailable)) {
            return;
        }

        $lock = $this->lockFactory->createLockFromKey(
            new Key('domain_purchase.'.$domain->getLdhName().'.'.$connector->getId()),
            ttl: 600,
            autoRelease: false
        );

        if (!$lock->acquire()) {
            $this->logger->notice('Purchase attempt is already launched for this domain name with this connector', [
                'watchlist' => $message->watchlistToken,
                'connector' => $connector->getId(),
                'ldhName' => $message->ldhName,
                'provider' => $connector->getProvider()->value,
            ]);

            return;
        }

        // Checked under the lock: the domain name must not be ordered twice for the same release
        if (null !== $this->domainPurchaseSuccessRepository->findOneBy([
            'domain' => $domain,
            'connector' => $connector,
            'domainUpdatedAt' => $message->updatedAt,
        ])) {
            $lock->release();

            return;
        }

        $this->logger->notice('Watchlist is linked to a connector : a purchase attempt will be made for this domain name', [
            'watchlist' => $message->watchlistToken,
            'connector' => $connector->getId(),
            'ldhName' => $message->ldhName,
            'provider' => $connector->getProvider()->value,
        ]);

        try {
            $provider = $connector->getProvider();

            if (null === $provider) {
                throw new \InvalidArgumentException('Provider not found');
            }

            $connectorProviderClass = $provider->getConnectorProvider();
            /** @var AbstractProvider $connectorProvider */
            $connectorProvider = $this->locator->get($connectorProviderClass);

            /*
             * The user is authenticated to ensure that the credentials are still valid.
             * If no errors occur, the purchase is attempted.
             */
            $connectorProvider->authenticate($connector->getAuthData());

            $connectorProvider->orderDomain($domain, $this->kernel->isDebug());
        } catch (\Throwable $exception) {
            $lock->release();

            /*
             * The purchase was not successful (for several possible reasons that we have not determined).
             * The exception is raised to try again. The user is informed once all the attempts have failed.
             *
             * @see OrderDomainFailureListener
             */
            $this->logger->warning('Unable to complete purchase', [
                'watchlist' => $message->watchlistToken,
                'connector' => $connector->getId(),
                'ldhName' => $message->ldhName,
                'provider' => $connector->getProvider()->value,
            ]);

            if ($this->influxdbEnabled) {
                $this->influxdbService->addDomainOrderPoint($connector, $domain, false);
            }

            throw $exception;
        }

        /*
         * The purchase was successful. From here nothing is rethrown: a retry of this message would order the domain name again.
         */
        $this->logger->notice('Watchlist is linked to connector : a purchase was successfully made for this domain name', [
            'watchlist' => $message->watchlistToken,
            'connector' => $connector->getId(),
            'ldhName' => $message->ldhName,
            'provider' => $connector->getProvider()->value,
        ]);

        try {
            $this->em->persist((new DomainPurchaseSuccess())
                ->setDomain($domain)
                ->setConnector($connector)
                ->setConnectorProvider($connector->getProvider())
                ->setDomainOrderedAt(new \DateTimeImmutable())
                ->setUser($watchlist->getUser())
                ->setDomainDeletedAt($domain->getUpdatedAt())
                ->setDomainUpdatedAt($message->updatedAt));
            $this->em->flush();
        } catch (\Throwable $exception) {
            $this->logger->critical('The domain name was purchased but the purchase could not be saved', [
                'connector' => $connector->getId(),
                'ldhName' => $message->ldhName,
                'exception' => $exception,
            ]);
        }

        try {
            if ($this->influxdbEnabled) {
                $this->influxdbService->addDomainOrderPoint($connector, $domain, true);
            }
            $notification = (new DomainOrderNotification($this->sender, $domain, $connector));
            $this->mailer->send($notification->asEmailMessage(new Recipient($watchlist->getUser()->getEmail()))->getMessage());
            $this->chatNotificationService->trySendChatNotification($watchlist, $notification);
        } catch (\Throwable $exception) {
            $this->logger->error('The domain name was purchased but the user could not be notified', [
                'connector' => $connector->getId(),
                'ldhName' => $message->ldhName,
                'exception' => $exception,
            ]);
        }
    }
}
