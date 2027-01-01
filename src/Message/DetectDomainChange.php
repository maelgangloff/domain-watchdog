<?php

namespace App\Message;

final class DetectDomainChange
{
    // Not promoted, so that messages queued by an older version still get the default value
    public bool $deleted = false;

    /** The events with a greater id were added by the update */
    public ?int $lastEventId = null;

    public function __construct(
        public string $watchlistToken,
        public string $ldhName,
        public \DateTimeImmutable $updatedAt,
        bool $deleted = false,
        ?int $lastEventId = null,
    ) {
        $this->deleted = $deleted;
        $this->lastEventId = $lastEventId;
    }
}
