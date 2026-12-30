<?php

namespace App\Message;

final class OrderDomain
{
    // Not promoted, so that messages queued by an older version still get the default value
    public bool $confirmedAvailable = false;

    public function __construct(
        public string $watchlistToken,
        public string $ldhName,
        public \DateTimeImmutable $updatedAt,
        bool $confirmedAvailable = false,
    ) {
        $this->confirmedAvailable = $confirmedAvailable;
    }
}
