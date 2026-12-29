<?php

namespace App\Tests\Service\Provider;

use App\Exception\Provider\ForbiddenHostException;
use App\Service\Provider\EppClientProvider;
use App\Service\PublicHostResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class EppClientProviderTest extends KernelTestCase
{
    public function testDoesNotConnectToInternalHost(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

        $resolver = new class extends PublicHostResolver {
            protected function lookup(string $host): array
            {
                return ['127.0.0.1'];
            }
        };

        $provider = new EppClientProvider(
            new ArrayAdapter(),
            self::getContainer()->get('serializer'),
            self::getContainer()->get('validator'),
            $resolver,
        );

        try {
            $provider->authenticate([
                'waiveRetractationPeriod' => true,
                'acceptConditions' => true,
                'ownerLegalAge' => true,
                'version' => '1.0',
                'language' => 'en',
                'hostname' => 'tls://127-0-0-1.nip.io',
                'port' => $port,
                'auth' => ['username' => 'user', 'password' => 'password', 'ssl' => []],
                'domain' => [
                    'period' => 1,
                    'unit' => 'y',
                    'registrant' => 'registrant',
                    'password' => 'password',
                    'contacts' => ['admin' => 'contact'],
                ],
            ]);
            $this->fail('The internal host should have been rejected');
        } catch (ForbiddenHostException) {
        }

        $read = [$server];
        $write = $except = null;
        $this->assertSame(0, stream_select($read, $write, $except, 0, 100000), 'No connection must reach the internal host');
    }
}
