<?php

namespace App\Service\Provider;

use App\Dto\Connector\AutodnsProviderDto;
use App\Dto\Connector\DefaultProviderDto;
use App\Entity\Domain;
use App\Exception\Provider\InvalidLoginException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\HttpClient\HttpOptions;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[Autoconfigure(public: true)]
class AutodnsProvider extends AbstractProvider
{
    protected string $dtoClass = AutodnsProviderDto::class;

    /** @var AutodnsProviderDto */
    protected DefaultProviderDto $authData;

    public function __construct(
        CacheItemPoolInterface $cacheItemPool,
        DenormalizerInterface&NormalizerInterface $serializer,
        private readonly HttpClientInterface $client,
        ValidatorInterface $validator,
    ) {
        parent::__construct($cacheItemPool, $serializer, $validator);
    }

    private const BASE_URL = 'https://api.autodns.com';

    /**
     * Order a domain name with the Gandi API.
     *
     * @throws \Exception
     * @throws TransportExceptionInterface
     * @throws DecodingExceptionInterface
     */
    public function orderDomain(Domain $domain, bool $dryRun = false): void
    {
        $ldhName = $domain->getLdhName();
        if (!$ldhName) {
            throw new \InvalidArgumentException('Domain name cannot be null');
        }

        if ($dryRun) {
            return;
        }

        $this->client->request(
            'POST',
            '/v1/domain',
            (new HttpOptions())
                ->setAuthBasic($this->authData->username, $this->authData->password)
                ->setHeader('Accept', 'application/json')
                ->setHeader('X-Domainrobot-Context', (string) $this->authData->context)
                ->setBaseUri(self::BASE_URL)
                ->setJson([
                    'name' => $ldhName,
                    'ownerc' => [
                        'id' => $this->authData->contactid,
                    ],
                    'adminc' => [
                        'id' => $this->authData->contactid,
                    ],
                    'techc' => [
                        'id' => $this->authData->contactid,
                    ],
                    'confirmOrder' => $this->authData->ownerConfirm,
                    'nameServers' => [
                        [
                            'name' => 'a.ns14.net',
                        ],
                        [
                            'name' => 'b.ns14.net',
                        ],
                        [
                            'name' => 'c.ns14.net',
                        ],
                        [
                            'name' => 'd.ns14.net',
                        ],
                    ],
                ])
                ->toArray()
        )->toArray();
    }

    public function isSupported(Domain ...$domainList): bool
    {
        return true;
    }

    protected function getSupportedTldList(): array
    {
        return [];
    }

    /**
     * @throws InvalidArgumentException
     */
    protected function getCachedTldList(): CacheItemInterface
    {
        return $this->cacheItemPool->getItem('app.provider.autodns.supported-tld');
    }

    /**
     * @throws TransportExceptionInterface
     * @throws InvalidLoginException
     */
    protected function assertAuthentication(): void
    {
        $response = $this->client->request(
            'GET',
            '/v1/hello',
            (new HttpOptions())
                ->setAuthBasic($this->authData->username, $this->authData->password)
                ->setHeader('Accept', 'application/json')
                ->setHeader('X-Domainrobot-Context', (string) $this->authData->context)
                ->setBaseUri(self::BASE_URL)
                ->toArray()
        );

        if (Response::HTTP_OK !== $response->getStatusCode()) {
            throw InvalidLoginException::fromIdentifier($this->authData->username);
        }
    }
}
