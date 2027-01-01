<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Connector;
use App\Entity\Domain;
use App\Entity\User;
use App\Entity\Watchlist;
use App\Notifier\TestChatNotification;
use App\Service\ChatNotificationService;
use App\Service\Provider\AbstractProvider;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Notifier\Exception\ExceptionInterface as NotifierExceptionInterface;
use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

readonly class WatchlistUpdateProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private ParameterBagInterface $parameterBag,
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private LoggerInterface $logger,
        private ChatNotificationService $chatNotificationService,
        #[Autowire(service: 'service_container')]
        private ContainerInterface $locator,
    ) {
    }

    /**
     * @param Watchlist $data
     *
     * @return Watchlist
     *
     * @throws ExceptionInterface
     * @throws \Exception
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        /** @var User $user */
        $user = $this->security->getUser();
        $data->setUser($user)->setToken($uriVariables['token'] ?? $data->getToken());

        if ($this->parameterBag->get('limited_features')) {
            if (!isset($uriVariables['token']) && $user->getWatchlists()->count() >= (int) $this->parameterBag->get('limit_max_watchlist')) {
                $this->logger->notice('User tried to create a Watchlist : the maximum number of Watchlists has been reached', [
                    'username' => $user->getUserIdentifier(),
                ]);

                throw new AccessDeniedHttpException('You have exceeded the maximum number of Watchlists allowed');
            }

            if ($data->getDomains()->count() > (int) $this->parameterBag->get('limit_max_watchlist_domains')) {
                $this->logger->notice('User tried to update a Watchlist : the maximum number of domains has been reached for this Watchlist', [
                    'username' => $user->getUserIdentifier(),
                    'watchlist' => $data->getToken(),
                ]);

                throw new AccessDeniedHttpException('You have exceeded the maximum number of domain names allowed in this Watchlist');
            }

            $userWatchlists = $user->getWatchlists();

            /** @var Domain[] $trackedDomains */
            $trackedDomains = $userWatchlists
                ->filter(fn (Watchlist $wl) => $wl->getToken() !== $data->getToken())
                ->reduce(fn (array $acc, Watchlist $wl) => [...$acc, ...$wl->getDomains()->toArray()], []);

            /** @var Domain $domain */
            foreach ($data->getDomains()->getIterator() as $domain) {
                if (in_array($domain, $trackedDomains)) {
                    $ldhName = $domain->getLdhName();
                    $this->logger->notice('User tried to update a Watchlist : it is forbidden to register the same domain name twice with limited mode', [
                        'username' => $user->getUserIdentifier(),
                        'watchlist' => $data->getToken(),
                        'ldhName' => $ldhName,
                    ]);

                    throw new AccessDeniedHttpException("It is forbidden to register the same domain name twice in your watchlists with limited mode ($ldhName)");
                }
            }

            if (null !== $data->getWebhookDsn() && count($data->getWebhookDsn()) > (int) $this->parameterBag->get('limit_max_watchlist_webhooks')) {
                $this->logger->notice('User tried to update a Watchlist : the maximum number of webhooks has been reached', [
                    'username' => $user->getUserIdentifier(),
                    'watchlist' => $data->getToken(),
                ]);

                throw new AccessDeniedHttpException('You have exceeded the maximum number of webhooks allowed in this Watchlist');
            }
        }

        $connector = $data->getConnector();

        if ($connector && !$user->getConnectors()->contains($connector)) {
            $this->logger->notice('Connector does not belong to the user', [
                'username' => $user->getUserIdentifier(),
                'connector' => $connector->getId(),
            ]);

            throw new AccessDeniedHttpException('You cannot create a Watchlist with a connector that does not belong to you');
        }

        // A disabled Watchlist neither notifies nor orders. It must always be possible to disable it, even if a webhook or the connector no longer works.
        if ($data->isEnabled()) {
            $this->checkWebhooks($data, $user);

            if ($connector) {
                $this->checkConnector($data, $connector, $user);
            }
        }

        $this->persistProcessor->process($data, $operation, $uriVariables, $context);

        return $data;
    }

    private function checkWebhooks(Watchlist $data, User $user): void
    {
        try {
            $this->chatNotificationService->sendChatNotification($data, new TestChatNotification());
        } catch (NotifierExceptionInterface|HttpClientExceptionInterface $exception) {
            $this->logger->notice('The test notification could not be sent to the webhooks of this Watchlist', [
                'username' => $user->getUserIdentifier(),
                'watchlist' => $data->getToken(),
                'exception' => $exception,
            ]);

            // Do not expose the cause, it would give information about the network of the server
            throw new BadRequestHttpException('The test notification could not be sent, please check the webhooks of this Watchlist');
        }
    }

    /**
     * @throws ExceptionInterface
     * @throws \Exception
     */
    private function checkConnector(Watchlist $data, Connector $connector, User $user): void
    {
        /** @var Domain $domain */
        foreach ($data->getDomains()->getIterator() as $domain) {
            if ($domain->getDeleted()) {
                $ldhName = $domain->getLdhName();

                throw new BadRequestHttpException("To add a connector, no domain in this Watchlist must have already expired ($ldhName)");
            }
        }

        $connectorProviderClass = $connector->getProvider()->getConnectorProvider();
        /** @var AbstractProvider $connectorProvider */
        $connectorProvider = $this->locator->get($connectorProviderClass);

        $connectorProvider->authenticate($connector->getAuthData());
        $supported = $connectorProvider->isSupported(...$data->getDomains()->toArray());

        if (!$supported) {
            $this->logger->debug('Connector does not support all TLDs in this Watchlist', [
                'username' => $user->getUserIdentifier(),
                'connector' => $connector->getId(),
                'provider' => $connector->getProvider()->value,
            ]);

            throw new BadRequestHttpException('This connector does not support all TLDs in this Watchlist');
        }
    }
}
