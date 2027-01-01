<?php

namespace App\Tests\Service;

use App\Exception\Provider\ForbiddenHostException;
use App\Service\PublicHostResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicHostResolverTest extends TestCase
{
    /**
     * @param list<string> $ips
     */
    private static function resolverReturning(array $ips): PublicHostResolver
    {
        return new class($ips) extends PublicHostResolver {
            public function __construct(private readonly array $ips)
            {
            }

            protected function lookup(string $host): array
            {
                return $this->ips;
            }
        };
    }

    public static function forbiddenIps(): iterable
    {
        foreach ([
            '127.0.0.1', '10.0.0.1', '172.16.0.1', '192.168.1.1', '169.254.169.254', '0.0.0.0',
            '100.100.100.200', '192.0.0.192', '224.0.0.1', '239.255.255.255', '255.255.255.255',
            '::1', '::', '::127.0.0.1', '::ffff:169.254.169.254', 'fd00:ec2::254', 'fe80::1', 'ff02::1',
            '64:ff9b::a9fe:a9fe', '2002:7f00:1::',
        ] as $ip) {
            yield $ip => [$ip];
        }
    }

    #[DataProvider('forbiddenIps')]
    public function testRejectsHostResolvingToNonPublicIp(string $ip): void
    {
        $this->expectException(ForbiddenHostException::class);
        self::resolverReturning([$ip])->resolve('epp.example.com');
    }

    #[DataProvider('forbiddenIps')]
    public function testRejectsNonPublicIpLiteral(string $ip): void
    {
        $this->expectException(ForbiddenHostException::class);
        (new PublicHostResolver())->resolve($ip);
    }

    public function testRejectsHostWithAtLeastOneNonPublicIp(): void
    {
        $this->expectException(ForbiddenHostException::class);
        self::resolverReturning(['8.8.8.8', '10.0.0.1'])->resolve('epp.example.com');
    }

    public function testRejectsUnresolvableHost(): void
    {
        $this->expectException(ForbiddenHostException::class);
        self::resolverReturning([])->resolve('epp.example.com');
    }

    public function testReturnsPublicIp(): void
    {
        $this->assertSame('8.8.8.8', self::resolverReturning(['8.8.8.8', '1.1.1.1'])->resolve('epp.example.com'));
        $this->assertSame('2606:4700:4700::1111', self::resolverReturning(['2606:4700:4700::1111'])->resolve('epp.example.com'));
    }
}
