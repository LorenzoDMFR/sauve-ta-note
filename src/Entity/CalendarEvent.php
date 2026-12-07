<?php

namespace App\Entity;

use App\Repository\CalendarEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One event of a class timetable, imported from the class ICS feed.
 * The events of a class are all replaced at each sync: the feed has no stable ids.
 * Display only: tutoring slots never point to an event.
 */
#[ORM\Entity(repositoryClass: CalendarEventRepository::class)]
#[ORM\Index(columns: ['school_class_id', 'start_at'])]
class CalendarEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SchoolClass $schoolClass;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $startAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $endAt;

    /** COURS, TD, Réunion... (third part of the WebAurion title) */
    #[ORM\Column(length: 40)]
    private string $kind = '';

    #[ORM\Column(length: 120)]
    private string $subject = '';

    #[ORM\Column(length: 160)]
    private string $detail = '';

    #[ORM\Column(length: 80)]
    private string $room = '';

    #[ORM\Column(length: 255)]
    private string $teachers = '';

    public function __construct(SchoolClass $schoolClass, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt)
    {
        $this->schoolClass = $schoolClass;
        $this->startAt = $startAt;
        $this->endAt = $endAt;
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

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getDetail(): string
    {
        return $this->detail;
    }

    public function getRoom(): string
    {
        return $this->room;
    }

    public function getTeachers(): string
    {
        return $this->teachers;
    }

    /**
     * Short label for the week grid:
     *   TD + detail                    ("TD Probabilités")
     *   last part of a precise detail  ("Informatique" / "Algorithmique - Langage C" gives "Langage C")
     *   otherwise the subject, or the kind when there is no subject.
     */
    public function getLabel(): string
    {
        $subject = '' !== $this->subject ? $this->subject : $this->kind;
        if ('TD' === mb_strtoupper($this->kind) && '' !== $this->detail) {
            return 'TD '.$this->detail;
        }
        if ('' !== $this->detail && $this->detail !== $subject && !str_starts_with($this->detail, $subject)) {
            $parts = explode(' - ', $this->detail);

            return trim((string) end($parts));
        }

        return '' !== $subject ? $subject : 'Cours';
    }

    public function fill(string $kind, string $subject, string $detail, string $room, string $teachers): static
    {
        $this->kind = mb_substr($kind, 0, 40);
        $this->subject = mb_substr($subject, 0, 120);
        $this->detail = mb_substr($detail, 0, 160);
        $this->room = mb_substr($room, 0, 80);
        $this->teachers = mb_substr($teachers, 0, 255);

        return $this;
    }

    public function sameTimesAs(\DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        return $this->startAt == $start && $this->endAt == $end;
    }
}
