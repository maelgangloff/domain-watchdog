<?php

namespace App\Service;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use App\Entity\Tld;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * The Symfony router refuses to generate a path that contains a "." segment, which is the identifier of the root TLD.
 * Without this decorator, any response containing the root TLD (e.g. the domain "com") would fail.
 */
#[AsDecorator('api_platform.symfony.iri_converter')]
readonly class RootTldIriConverter implements IriConverterInterface
{
    private const string PLACEHOLDER = 'root-tld';

    public function __construct(
        #[AutowireDecorated]
        private IriConverterInterface $inner,
    ) {
    }

    public function getResourceFromIri(string $iri, array $context = [], ?Operation $operation = null): object
    {
        return $this->inner->getResourceFromIri($iri, $context, $operation);
    }

    public function getIriFromResource(object|string $resource, int $referenceType = UrlGeneratorInterface::ABS_PATH, ?Operation $operation = null, array $context = []): ?string
    {
        if (!$resource instanceof Tld || OfficialDataService::DOMAIN_DOT !== $resource->getTld()) {
            return $this->inner->getIriFromResource($resource, $referenceType, $operation, $context);
        }

        $iri = $this->inner->getIriFromResource((new Tld())->setTld(self::PLACEHOLDER), $referenceType, $operation, $context);

        return null === $iri ? null : preg_replace('#/'.self::PLACEHOLDER.'$#D', '/%2E', $iri);
    }
}
