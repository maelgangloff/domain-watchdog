<?php

namespace App\MessageHandler;

use App\Entity\Domain;
use App\Entity\Watchlist;
use App\Message\OrderDomain;
use App\Message\ProcessWatchlist;
use App\Message\UpdateDomain;
use App\Repository\DomainRepository;
use App\Repository\WatchlistRepository;
use App\Service\Provider\AbstractProvider;
use App\Service\Provider\CheckDomainProviderInterface;
use App\Service\RDAPService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class ProcessWatchlistHandler
{
    public function __construct(
        private RDAPService $RDAPService,
        private MessageBusInterface $bus,
        private WatchlistRepository $watchlistRepository,
        private DomainRepository $domainRepository,
        private LoggerInterface $logger,
        #[Autowire(service: 'service_container')]
        private ContainerInterface $locator,
    ) {
    }

    /**
     * @throws \Throwable
     */
    public function __invoke(ProcessWatchlist $message): void
    {
        /** @var ?Watchlist $watchlist */
        $watchlist = $this->watchlistRepository->findOneBy(['token' => $message->watchlistToken]);

        // The Watchlist may have been removed since the message was sent
        if (null === $watchlist) {
            return;
        }

        $this->logger->debug('Domain names listed in the Watchlist will be updated', [
            'watchlist' => $message->watchlistToken,
        ]);

        /*
         * A domain name is updated if one or more of these conditions are met:
         * - was updated more than 7 days ago
         * - has statuses that suggest it will expire soon AND was updated more than 15 minutes ago
         * - has specific statuses that suggest there is a dispute between the registrant and the registrar AND was updated more than a day ago
         */

        $domains = $this->domainRepository->getWatchlistDomains($watchlist);

        if ([] === $domains) {
            return;
        }

        foreach ($domains as $domain) {
            if (!$this->RDAPService->isToBeUpdated($domain, false, null !== $watchlist->getConnector())) {
                continue;
            }

            $this->bus->dispatch(new UpdateDomain($domain->getLdhName(), $watchlist->getToken(), false));
        }

        /** @var AbstractProvider $connectorProvider */
        $connectorProvider = $this->getConnectorProvider($watchlist);

        if ($connectorProvider instanceof CheckDomainProviderInterface) {
            $connector = $watchlist->getConnector();
            $domainList = array_map(fn (Domain $d) => $d->getLdhName(), $domains);

            try {
                $connectorProvider->authenticate($connector->getAuthData());
                $checkedDomains = $connectorProvider->checkDomains(...$domainList);
            } catch (\Throwable $exception) {
                $this->logger->warning('Unable to check domain names availability with this connector', [
                    'connector' => $connector->getId(),
                    'ldhName' => $domainList,
                    'exception' => $exception,
                ]);

                // Checked again in 5 minutes
                return;
            }

            // The provider is chosen by the user, so its answer only triggers an order for this Watchlist
            foreach ($domains as $domain) {
                if (in_array($domain->getLdhName(), $checkedDomains)) {
                    $this->bus->dispatch(new OrderDomain($watchlist->getToken(), $domain->getLdhName(), $domain->getUpdatedAt(), true));
                }
            }
        }
    }

    private function getConnectorProvider(Watchlist $watchlist): ?object
    {
        $connector = $watchlist->getConnector();
        if (null === $connector || null === $connector->getProvider()) {
            return null;
        }

        $providerClass = $connector->getProvider()->getConnectorProvider();

        return $this->locator->get($providerClass);
    }
}
