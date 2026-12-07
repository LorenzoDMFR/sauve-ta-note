<?php

namespace App\Entity;

use App\Repository\SessionReportRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The report a tutor fills after a session, one per tutee (= one per request).
 * Subject, date and time come from the request and its slot.
 * Deleted with the request (one year after the session, see app:housekeeping).
 */
#[ORM\Entity(repositoryClass: SessionReportRepository::class)]
class SessionReport
{
    public const TEXT_MAX = 1000;
    public const DURATION_STEP = 15;
    public const DURATION_MAX = 240;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private TutoringRequest $request;

    /** The tutee did not come: no notion, no time counted. */
    #[ORM\Column]
    private bool $tuteeAbsent = false;

    /** Real length of the session (the slot length by default). */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $durationMinutes;

    /** @var Collection<int, Notion> */
    #[ORM\ManyToMany(targetEntity: Notion::class)]
    #[ORM\JoinTable(name: 'session_report_notion')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    // A notion used in a report cannot be deleted (it is archived or merged instead).
    #[ORM\InverseJoinColumn(onDelete: 'RESTRICT')]
    #[ORM\OrderBy(['name' => 'ASC'])]
    private Collection $notions;

    /** Where the tutee stood before the session (free text, optional). */
    #[ORM\Column(name: 'notes_before', type: Types::TEXT, nullable: true)]
    private ?string $before = null;

    /** What is understood now, what is left to work on (free text, optional). */
    #[ORM\Column(name: 'notes_after', type: Types::TEXT, nullable: true)]
    private ?string $after = null;

    #[ORM\Column]
    private \DateTimeImmutable $submittedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct(TutoringRequest $request, \DateTimeImmutable $now)
    {
        $this->request = $request;
        $this->durationMinutes = $request->getSlot()->getDurationMinutes();
        $this->notions = new ArrayCollection();
        $this->submittedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRequest(): TutoringRequest
    {
        return $this->request;
    }

    public function isTuteeAbsent(): bool
    {
        return $this->tuteeAbsent;
    }

    public function getDurationMinutes(): int
    {
        return $this->durationMinutes;
    }

    /** Minutes that count as tutoring time (0 when the tutee was absent). */
    public function getCountedMinutes(): int
    {
        return $this->tuteeAbsent ? 0 : $this->durationMinutes;
    }

    /** @return Collection<int, Notion> */
    public function getNotions(): Collection
    {
        return $this->notions;
    }

    public function hasNotion(Notion $notion): bool
    {
        return $this->notions->contains($notion);
    }

    public function getBefore(): ?string
    {
        return $this->before;
    }

    public function getAfter(): ?string
    {
        return $this->after;
    }

    public function getSubmittedAt(): \DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Replaces the content. Rules (notions of the right subject, duration...)
     * are checked by ReportService before.
     *
     * @param list<Notion> $notions
     */
    public function fill(bool $absent, int $minutes, array $notions, ?string $before, ?string $after): void
    {
        $this->tuteeAbsent = $absent;
        $this->durationMinutes = $absent ? 0 : $minutes;
        $this->notions->clear();
        if (!$absent) {
            foreach ($notions as $notion) {
                $this->notions->add($notion);
            }
        }
        $this->before = self::text($before);
        $this->after = $absent ? null : self::text($after);
    }

    public function touch(\DateTimeImmutable $now): void
    {
        $this->updatedAt = $now;
    }

    private static function text(?string $text): ?string
    {
        $text = trim((string) $text);

        return '' === $text ? null : mb_substr($text, 0, self::TEXT_MAX);
    }
}
