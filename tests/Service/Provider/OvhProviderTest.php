<?php

namespace App\Tests\Service\Provider;

use App\Entity\Domain;
use App\Exception\Provider\DomainOrderFailedException;
use App\Service\Provider\OvhProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Ovh\Api;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class OvhProviderTest extends KernelTestCase
{
    public static function offerProvider(): array
    {
        $offer = ['action' => 'create', 'orderable' => true, 'pricingMode' => 'create-default'];

        return [
            'standard price' => [$offer, 'create-default', true],
            'premium price accepted' => [['pricingMode' => 'create-premium'] + $offer, 'create-premium', true],
            'premium price not accepted' => [['pricingMode' => 'create-premium'] + $offer, 'create-default', false],
            'transfer' => [['action' => 'transfer'] + $offer, 'create-default', false],
            'not orderable' => [['orderable' => false] + $offer, 'create-default', false],
        ];
    }

    #[DataProvider('offerProvider')]
    public function testOnlyExpectedOffersArePaid(array $offer, string $pricingMode, bool $paid): void
    {
        $requests = [];

        try {
            $this->order($offer, $pricingMode, new Response(200, [], '{}'), false, $requests);
            $this->assertTrue($paid);
        } catch (DomainOrderFailedException) {
            $this->assertFalse($paid);
        }

        $this->assertCount($paid ? 1 : 0, $this->payments($requests));
    }

    public function testDryRunDoesNotPay(): void
    {
        $requests = [];
        $this->order(self::offerProvider()['standard price'][0], 'create-default', new Response(200, [], '{}'), true, $requests);

        $this->assertSame([], $this->payments($requests));
    }

    public static function paymentFailureProvider(): array
    {
        return [
            'refused' => [new Response(400, [], '{"message": "No payment method"}'), ClientException::class],
            'no answer' => [new ConnectException('Timeout', new Request('POST', '/')), UnrecoverableMessageHandlingException::class],
            'gateway error' => [new Response(504), UnrecoverableMessageHandlingException::class],
            'unreadable answer' => [new Response(200, [], '<html>'), UnrecoverableMessageHandlingException::class],
        ];
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    #[DataProvider('paymentFailureProvider')]
    public function testUnknownPaymentIsNotRetried(Response|\Throwable $answer, string $expected): void
    {
        $this->expectException($expected);
        $requests = [];
        $this->order(self::offerProvider()['standard price'][0], 'create-default', $answer, false, $requests);
    }

    private function order(array $offer, string $pricingMode, Response|\Throwable $paymentAnswer, bool $dryRun, array &$requests): void
    {
        $json = fn (mixed $data) => new Response(200, [], json_encode($data));
        $rules = array_map(fn (array $route) => ['method' => $route['method'], 'path' => '/*'], OvhProvider::REQUIRED_ROUTES);

        // Every request is answered according to its path
        $answer = fn (Request $request) => match (true) {
            str_ends_with($request->getUri()->getPath(), '/auth/time') => new Response(200, [], (string) time()),
            str_ends_with($request->getUri()->getPath(), '/auth/currentCredential') => $json(['expiration' => null, 'status' => 'validated', 'rules' => $rules]),
            str_ends_with($request->getUri()->getPath(), '/order/cart') => $json(['cartId' => 'cart']),
            str_ends_with($request->getUri()->getPath(), '/cart/domain') => 'GET' === $request->getMethod() ? $json([$offer]) : $json(['itemId' => 1]),
            str_ends_with($request->getUri()->getPath(), '/checkout') && 'POST' === $request->getMethod() => $paymentAnswer,
            default => $json([]),
        };
        $stack = HandlerStack::create(new MockHandler(array_fill(0, 30, $answer)));
        $stack->push(Middleware::history($requests));
        $api = new Api('key', 'secret', 'ovh-eu', 'consumer', new Client(['handler' => $stack]));

        $container = self::getContainer();
        $provider = new class($api, $container->get(CacheItemPoolInterface::class), $container->get(SerializerInterface::class), $container->get(ValidatorInterface::class)) extends OvhProvider {
            public function __construct(private readonly Api $api, mixed ...$arguments)
            {
                parent::__construct(...$arguments);
            }

            protected function createClient(): Api
            {
                return $this->api;
            }
        };

        $provider->authenticate([
            'waiveRetractationPeriod' => true,
            'acceptConditions' => true,
            'ownerLegalAge' => true,
            'appKey' => 'key',
            'appSecret' => 'secret',
            'apiEndpoint' => 'ovh-eu',
            'consumerKey' => 'consumer',
            'pricingMode' => $pricingMode,
            'ovhSubsidiary' => 'FR',
        ]);
        $provider->orderDomain((new Domain())->setLdhName('example.com'), $dryRun);
    }

    private function payments(array $requests): array
    {
        return array_filter($requests, fn (array $r) => 'POST' === $r['request']->getMethod() && str_ends_with($r['request']->getUri()->getPath(), '/checkout'));
    }
}
