<?php

namespace App\Tests\Service\Provider;

use App\Service\Provider\NamecheapProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class NamecheapProviderTest extends KernelTestCase
{
    public function testApiKeyIsNotInTheUrl(): void
    {
        $response = new MockResponse('<r><Errors/><CommandResponse><AddressGetListResult><List AddressId="1"/></AddressGetListResult></CommandResponse></r>');
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient($response));

        self::getContainer()->get(NamecheapProvider::class)->authenticate([
            'waiveRetractationPeriod' => true,
            'acceptConditions' => true,
            'ownerLegalAge' => true,
            'ApiUser' => 'user',
            'ApiKey' => 'secret-key',
        ]);

        $this->assertStringNotContainsString('secret-key', $response->getRequestUrl());
        $this->assertStringContainsString('ApiKey=secret-key', $response->getRequestOptions()['body']);
    }
}
