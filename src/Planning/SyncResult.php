<?php

namespace App\Planning;

final readonly class SyncResult
{
    public function __construct(
        public bool $success,
        public int $eventCount = 0,
        public int $newConflicts = 0,
        public ?string $error = null,
    ) {
    }
}
