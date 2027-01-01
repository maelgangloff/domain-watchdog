<?php

namespace App\Message;

final class DetectDomainChange
{
    // Not promoted, so that messages queued by an older version still get the default value
    public bool $deleted = false;

    public function __construct(
        public string $watchlistToken,
        public string $ldhName,
        public \DateTimeImmutable $updatedAt,
        bool $deleted = false,
    ) {
        $this->deleted = $deleted;
    }
}
