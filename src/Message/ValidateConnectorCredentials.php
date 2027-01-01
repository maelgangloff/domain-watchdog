<?php

namespace App\Message;

final class ValidateConnectorCredentials
{
    // Not promoted, so that messages queued by an older version still get the default value
    /** All the connectors when null */
    public ?string $connectorId = null;

    public function __construct(?string $connectorId = null)
    {
        $this->connectorId = $connectorId;
    }
}
