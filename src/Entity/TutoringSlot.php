<?php

namespace App\Entity;

use App\Repository\TutoringSlotRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A time range reserved for tutoring in one class, created by an admin.
 * It is independent from the imported timetable: renaming or removing
 * the event it was created from changes nothing.
 * Two active slots of the same class cannot overlap (PostgreSQL EXCLUDE constraint, see migrations).
 */
#[ORM\Entity(repositoryClass: TutoringSlotRepository::class)]
#[ORM\Index(columns: ['start_at'])]
#[ORM\Index(columns: ['school_class_id', 'start_at'])]
class TutoringSlot
{
    public const MIN_MINUTES = 30;
    public const MAX_MINUTES = 180;
    public const STEP_MINUTES = 15;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private SchoolClass $schoolClass;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $startAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $endAt;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $room = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Set when an admin deletes the slot (soft delete keeps the history). */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    /** A course that appeared on top of the slot after a timetable update. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $conflictNote = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $conflictSince = null;

    /** Created by tapping an event of the timetable (that event is then not a conflict). */
    #[ORM\Column(options: ['default' => false])]
    private bool $fromEvent = false;

    /** An admin decided to keep the slot despite the conflict. */
    #[ORM\Column]
    private bool $conflictAcknowledged = false;

    public function __construct(SchoolClass $schoolClass, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt, ?string $room = null, ?User $createdBy = null)
    {
        $this->schoolClass = $schoolClass;
        $this->startAt = $startAt;
        $this->endAt = $endAt;
        $this->setRoom($room);
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSchoolClass(): SchoolClass
    {
        return $this->schoolClass;
    }

    public function getStartAt(): \DateTimeImmutable
    {
        return $this->startAt;
    }

    public function getEndAt(): \DateTimeImmutable
    {
        return $this->endAt;
    }

    public function getDurationMinutes(): int
    {
        return intdiv($this->endAt->getTimestamp() - $this->startAt->getTimestamp(), 60);
    }

    public function isFromEvent(): bool
    {
        return $this->fromEvent;
    }

    public function setFromEvent(bool $fromEvent): static
    {
        $this->fromEvent = $fromEvent;

        return $this;
    }

    public function getRoom(): ?string
    {
        return $this->room;
    }

    public function setRoom(?string $room): static
    {
        $room = trim((string) $room);
        $this->room = '' === $room ? null : mb_substr($room, 0, 80);

        return $this;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function isCancelled(): bool
    {
        return null !== $this->cancelledAt;
    }

    public function cancel(\DateTimeImmutable $now): void
    {
        $this->cancelledAt = $now;
    }

    public function hasStarted(\DateTimeImmutable $now): bool
    {
        return $this->startAt <= $now;
    }

    public function isOver(\DateTimeImmutable $now): bool
    {
        return $this->endAt <= $now;
    }

    public function getConflictNote(): ?string
    {
        return $this->conflictNote;
    }

    public function getConflictSince(): ?\DateTimeImmutable
    {
        return $this->conflictSince;
    }

    public function hasConflict(): bool
    {
        return null !== $this->conflictNote;
    }

    public function hasOpenConflict(): bool
    {
        return null !== $this->conflictNote && !$this->conflictAcknowledged;
    }

    public function isConflictAcknowledged(): bool
    {
        return $this->conflictAcknowledged;
    }

    /** @return bool true when the conflict is new (someone must be told) */
    public function markConflict(string $note, \DateTimeImmutable $now): bool
    {
        $isNew = $this->conflictNote !== $note;
        if ($isNew) {
            $this->conflictNote = mb_substr($note, 0, 255);
            $this->conflictSince = $now;
            $this->conflictAcknowledged = false;
        }

        return $isNew;
    }

    public function clearConflict(): void
    {
        $this->conflictNote = null;
        $this->conflictSince = null;
        $this->conflictAcknowledged = false;
    }

    public function acknowledgeConflict(): void
    {
        $this->conflictAcknowledged = true;
    }

    public function __toString(): string
    {
        $tz = new \DateTimeZone('Europe/Paris');

        return $this->startAt->setTimezone($tz)->format('d/m/Y H:i').' → '.$this->endAt->setTimezone($tz)->format('H:i');
    }
}
