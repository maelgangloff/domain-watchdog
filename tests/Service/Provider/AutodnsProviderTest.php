<?php

namespace App\Tests\Service\Provider;

use App\Entity\Domain;
use App\Service\Provider\AutodnsProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class AutodnsProviderTest extends KernelTestCase
{
    public static function orderProvider(): array
    {
        return ['order' => [false, 200], 'dry run' => [true, 200], 'refused by the registrar' => [false, 400]];
    }

    #[DataProvider('orderProvider')]
    public function testOrder(bool $dryRun, int $status): void
    {
        $order = new MockResponse('{}', ['http_code' => $status]);
        $client = new MockHttpClient([new MockResponse('{}'), $order]);
        self::getContainer()->set(HttpClientInterface::class, $client);

        $provider = self::getContainer()->get(AutodnsProvider::class);
        $provider->authenticate([
            'waiveRetractationPeriod' => true,
            'acceptConditions' => true,
            'ownerLegalAge' => true,
            'username' => 'user',
            'password' => 'password',
            'contactid' => '42',
            'ownerConfirm' => true,
        ]);

        if (400 === $status) {
            $this->expectException(ClientException::class);
        }
        $provider->orderDomain((new Domain())->setLdhName('example.com'), $dryRun);

        $this->assertSame($dryRun ? 1 : 2, $client->getRequestsCount());
        if (!$dryRun) {
            $this->assertSame('POST', $order->getRequestMethod());
            $this->assertSame('https://api.autodns.com/v1/domain', $order->getRequestUrl());
            $body = json_decode($order->getRequestOptions()['body'], true);
            $this->assertSame('example.com', $body['name']);
            $this->assertSame(['id' => '42'], $body['ownerc']);
        }
    }
}
