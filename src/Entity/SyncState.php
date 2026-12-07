<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** How the last timetable syncs of a class went (stored in the class row, columns sync_*). */
#[ORM\Embeddable]
class SyncState
{
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastAttemptAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSuccessAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $failedAttempts = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $eventCount = 0;

    public function getLastAttemptAt(): ?\DateTimeImmutable
    {
        return $this->lastAttemptAt;
    }

    public function getLastSuccessAt(): ?\DateTimeImmutable
    {
        return $this->lastSuccessAt;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function getFailedAttempts(): int
    {
        return $this->failedAttempts;
    }

    public function getEventCount(): int
    {
        return $this->eventCount;
    }

    public function isHealthy(): bool
    {
        return null !== $this->lastSuccessAt && 0 === $this->failedAttempts;
    }

    public function recordSuccess(\DateTimeImmutable $now, int $eventCount): void
    {
        $this->lastAttemptAt = $now;
        $this->lastSuccessAt = $now;
        $this->lastError = null;
        $this->failedAttempts = 0;
        $this->eventCount = $eventCount;
    }

    public function recordFailure(\DateTimeImmutable $now, string $error): void
    {
        $this->lastAttemptAt = $now;
        $this->lastError = mb_substr($error, 0, 2000);
        ++$this->failedAttempts;
    }
}
