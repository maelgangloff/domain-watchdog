<?php

namespace App\EventListener;

use App\Config\DomainPurchaseFailureReason;
use App\Entity\DomainPurchaseFailure;
use App\Message\OrderDomain;
use App\Notifier\DomainOrderErrorNotification;
use App\Repository\DomainPurchaseFailureRepository;
use App\Repository\DomainRepository;
use App\Repository\WatchlistRepository;
use App\Service\ChatNotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Notifier\Recipient\Recipient;

/**
 * Tells the user that a domain name could not be purchased, once Messenger has given up.
 */
#[AsEventListener]
final readonly class OrderDomainFailureListener
{
    public function __construct(
        private string $mailerSenderEmail,
        private string $mailerSenderName,
        private WatchlistRepository $watchlistRepository,
        private DomainRepository $domainRepository,
        private DomainPurchaseFailureRepository $domainPurchaseFailureRepository,
        private EntityManagerInterface $em,
        private MailerInterface $mailer,
        private ChatNotificationService $chatNotificationService,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();

        if (!$message instanceof OrderDomain || $event->willRetry()) {
            return;
        }

        try {
            $this->reportFailure($message, $event->getThrowable());
        } catch (\Throwable $exception) {
            // An exception thrown from here would stop the worker
            $this->logger->error('The failure of a purchase could not be reported to the user', [
                'watchlist' => $message->watchlistToken,
                'ldhName' => $message->ldhName,
                'exception' => $exception,
            ]);
        }
    }

    private function reportFailure(OrderDomain $message, \Throwable $throwable): void
    {
        $watchlist = $this->watchlistRepository->findOneBy(['token' => $message->watchlistToken]);
        $domain = $this->domainRepository->findOneBy(['ldhName' => $message->ldhName]);
        $connector = $watchlist?->getConnector();

        if (null === $domain || null === $connector) {
            return;
        }

        // With some providers, a new order is sent every 5 minutes as long as the domain name is available: the user is told once
        if (null !== $this->domainPurchaseFailureRepository->findOneBy([
            'domain' => $domain,
            'connector' => $connector,
            'domainUpdatedAt' => $message->updatedAt,
            'reason' => DomainPurchaseFailureReason::Exception,
        ])) {
            return;
        }

        if ($throwable instanceof HandlerFailedException) {
            $throwable = $throwable->getPrevious() ?? $throwable;
        }

        $this->em->persist((new DomainPurchaseFailure())
            ->setDomain($domain)
            ->setExceptionClass($throwable::class)
            ->setExceptionMessage(mb_substr($throwable->getMessage(), 0, 255))
            ->setConnector($connector)
            ->setReason(DomainPurchaseFailureReason::Exception)
            ->setConnectorProvider($connector->getProvider())
            ->setUser($connector->getUser())
            ->setDomainDeletedAt($domain->getUpdatedAt())
            ->setDomainUpdatedAt($message->updatedAt));
        $this->em->flush();

        $notification = new DomainOrderErrorNotification(new Address($this->mailerSenderEmail, $this->mailerSenderName), $domain);
        $this->mailer->send($notification->asEmailMessage(new Recipient($watchlist->getUser()->getEmail()))->getMessage());
        $this->chatNotificationService->trySendChatNotification($watchlist, $notification);
    }
}
