<?php

namespace App\Exception\Provider;

class ForbiddenHostException extends AbstractProviderException
{
    /**
     * The message is deliberately the same whether the host is unresolvable or internal,
     * so that it cannot be used to enumerate internal DNS names.
     */
    public static function fromHost(string $host): self
    {
        return new self("The host cannot be resolved to a public IP address ($host)");
    }
}
