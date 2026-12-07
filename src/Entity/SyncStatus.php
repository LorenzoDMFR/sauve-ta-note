<?php

namespace App\Entity;

use App\Repository\SyncStatusRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A single row that remembers how the last timetable syncs went. */
#[ORM\Entity(repositoryClass: SyncStatusRepository::class)]
class SyncStatus
{
    public const ID = 1;

    #[ORM\Id]
    #[ORM\Column]
    private int $id = self::ID;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastAttemptAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSuccessAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column]
    private int $failedAttempts = 0;

    #[ORM\Column]
    private int $eventCount = 0;

    public function getId(): int
    {
        return $this->id;
    }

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
