<?php

namespace App\MessageHandler;

use App\Config\DomainPurchaseFailureReason;
use App\Config\EventAction;
use App\Entity\Connector;
use App\Entity\Domain;
use App\Entity\DomainEvent;
use App\Entity\DomainPurchaseFailure;
use App\Entity\DomainStatus;
use App\Entity\Watchlist;
use App\Message\DetectDomainChange;
use App\Notifier\DomainDeletedNotification;
use App\Notifier\DomainStatusUpdateNotification;
use App\Notifier\DomainUpdateNotification;
use App\Repository\DomainEventRepository;
use App\Repository\DomainPurchaseSuccessRepository;
use App\Repository\DomainRepository;
use App\Repository\DomainStatusRepository;
use App\Repository\WatchlistRepository;
use App\Service\ChatNotificationService;
use App\Service\InfluxdbService;
use App\Service\StatService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Notifier\Recipient\Recipient;

#[AsMessageHandler]
final readonly class DetectDomainChangeHandler
{
    private Address $sender;

    public function __construct(
        string $mailerSenderEmail,
        string $mailerSenderName,
        private LoggerInterface $logger,
        private MailerInterface $mailer,
        private StatService $statService,
        private DomainRepository $domainRepository,
        private WatchlistRepository $watchlistRepository,
        private ChatNotificationService $chatNotificationService,
        #[Autowire(param: 'influxdb_enabled')]
        private bool $influxdbEnabled,
        private InfluxdbService $influxdbService,
        private DomainEventRepository $domainEventRepository,
        private DomainStatusRepository $domainStatusRepository,
        private DomainPurchaseSuccessRepository $domainPurchaseSuccessRepository,
        private EntityManagerInterface $entityManager,
    ) {
        $this->sender = new Address($mailerSenderEmail, $mailerSenderName);
    }

    /**
     * @throws TransportExceptionInterface
     * @throws \Exception
     */
    public function __invoke(DetectDomainChange $message): void
    {
        /** @var ?Watchlist $watchlist */
        $watchlist = $this->watchlistRepository->findOneBy(['token' => $message->watchlistToken]);

        // The Watchlist may have been removed or disabled since the message was sent
        if (!$watchlist?->isEnabled()) {
            return;
        }

        /** @var Domain $domain */
        $domain = $this->domainRepository->findOneBy(['ldhName' => $message->ldhName]);
        $recipient = new Recipient($watchlist->getUser()->getEmail());

        if ($message->deleted) {
            $this->logger->info('Domain has been deleted from WHOIS: a notification is sent to user', [
                'ldhName' => $message->ldhName,
                'username' => $watchlist->getUser()->getUserIdentifier(),
            ]);

            $notification = new DomainDeletedNotification($this->sender, $domain);
            $this->mailer->send($notification->asEmailMessage($recipient)->getMessage());
            $this->chatNotificationService->trySendChatNotification($watchlist, $notification);

            return;
        }

        /*
         * For each event that occurred since the previous update of the domain name, or that was added by the current one
         */

        /** @var DomainEvent[] $newEvents */
        $newEvents = $this->domainEventRepository->findNewDomainEvents($domain, $message->updatedAt, $message->lastEventId);

        foreach ($newEvents as $event) {
            if (!in_array($event->getAction(), $watchlist->getTrackedEvents())) {
                continue;
            }

            $notification = new DomainUpdateNotification($this->sender, $event);

            $this->logger->info('New action has been detected on this domain name : an email is sent to user', [
                'event' => $event->getAction(),
                'ldhName' => $message->ldhName,
                'username' => $watchlist->getUser()->getUserIdentifier(),
            ]);

            $this->notify($watchlist, $domain, $notification);
        }

        /** @var DomainStatus $domainStatus */
        $domainStatus = $this->domainStatusRepository->findNewDomainStatus($domain, $message->updatedAt);

        if (null !== $domainStatus && count(array_intersect(
            $watchlist->getTrackedEppStatus(),
            [...$domainStatus->getAddStatus(), ...$domainStatus->getDeleteStatus()]
        ))) {
            $notification = new DomainStatusUpdateNotification($this->sender, $domain, $domainStatus);

            $this->logger->info('New domain status has been detected on this domain name : an email is sent to user', [
                'addStatus' => $domainStatus->getAddStatus(),
                'deleteStatus' => $domainStatus->getDeleteStatus(),
                'status' => $domain->getStatus(),
                'ldhName' => $message->ldhName,
                'username' => $watchlist->getUser()->getUserIdentifier(),
            ]);

            $this->notify($watchlist, $domain, $notification);
        }

        if ($watchlist->getConnector()) {
            $this->updateDomainPurchaseFailure($domain, $watchlist->getConnector(), $message);
        }
    }

    /**
     * @throws TransportExceptionInterface
     */
    private function notify(Watchlist $watchlist, Domain $domain, DomainUpdateNotification|DomainStatusUpdateNotification $notification): void
    {
        $recipient = new Recipient($watchlist->getUser()->getEmail());
        $this->mailer->send($notification->asEmailMessage($recipient)->getMessage());

        if ($this->influxdbEnabled) {
            $this->influxdbService->addDomainNotificationPoint($domain, 'email', true);
        }

        if (!empty($watchlist->getWebhookDsn())) {
            $sent = $this->chatNotificationService->trySendChatNotification($watchlist, $notification);

            if ($this->influxdbEnabled) {
                $this->influxdbService->addDomainNotificationPoint($domain, 'chat', $sent);
            }
        }

        $this->statService->incrementStat('stats.alert.sent');
    }

    private function updateDomainPurchaseFailure(Domain $domain, Connector $connector, DetectDomainChange $message): void
    {
        $registrationEvent = $this->domainEventRepository->findLastDomainEventByEventAction($domain, EventAction::Registration, false);
        if (!$registrationEvent || $registrationEvent->getDate() <= $message->updatedAt) {
            return;
        }

        // The registration may be the result of our own purchase. The clock of the registry may differ from ours.
        if ($this->domainPurchaseSuccessRepository->hasPurchaseSince($domain, $connector, $registrationEvent->getDate()->modify('-1 day'))) {
            return;
        }

        $this->entityManager->persist((new DomainPurchaseFailure())
            ->setDomain($domain)
            ->setConnector($connector)
            ->setReason(DomainPurchaseFailureReason::AlreadyRegistered)
            ->setConnectorProvider($connector->getProvider())
            ->setUser($connector->getUser())
            ->setDomainDeletedAt($domain->getUpdatedAt())
            ->setDomainUpdatedAt($message->updatedAt));

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
        }
    }
}
