<?php

namespace App\Service;

use App\Exception\Provider\ForbiddenHostException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Resolves user-supplied hosts while preventing access to the internal network (SSRF).
 *
 * Callers must connect to the returned IP address, not to the host name: resolving the name
 * a second time would allow the DNS answer to change after the check (DNS rebinding).
 */
class PublicHostResolver
{
    public const array FORBIDDEN_SUBNETS = [
        ...IpUtils::PRIVATE_SUBNETS,
        '100.64.0.0/10',  // RFC6598 (Carrier-grade NAT, also used by some cloud metadata services)
        '192.0.0.0/24',   // RFC6890 (IETF protocol assignments)
        '198.18.0.0/15',  // RFC2544 (Benchmarking)
        '224.0.0.0/4',    // RFC5771 (Multicast)
        '::/96',          // RFC4291 (IPv4-compatible addresses)
        '64:ff9b::/96',   // RFC6052 (NAT64)
        '64:ff9b:1::/48', // RFC8215 (Local-use NAT64)
        '2001::/32',      // RFC4380 (Teredo)
        '2002::/16',      // RFC3056 (6to4)
        'fec0::/10',      // RFC3879 (Site-local)
        'ff00::/8',       // RFC4291 (Multicast)
    ];

    /**
     * @return string a public IP address of the host
     *
     * @throws ForbiddenHostException when the host is unresolvable, or if any of its addresses is not public
     */
    public function resolve(string $host): string
    {
        $ips = false !== filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->lookup($host);

        if ([] === $ips) {
            throw ForbiddenHostException::fromHost($host);
        }

        foreach ($ips as $ip) {
            if (false === filter_var($ip, FILTER_VALIDATE_IP)
                || IpUtils::checkIp($ip, self::FORBIDDEN_SUBNETS)) {
                throw ForbiddenHostException::fromHost($host);
            }
        }

        return $ips[0];
    }

    /**
     * @return list<string>
     */
    protected function lookup(string $host): array
    {
        $ips = gethostbynamel($host);
        if (false !== $ips && [] !== $ips) {
            return $ips;
        }

        // IPv6-only host
        $records = @dns_get_record($host, DNS_AAAA);

        return false === $records ? [] : array_column($records, 'ipv6');
    }
}
