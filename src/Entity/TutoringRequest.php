<?php

namespace App\Entity;

use App\Enum\RequestStatus;
use App\Repository\TutoringRequestRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A request from a tutee to a tutor on a slot. A "session" is simply an
 * accepted request: no extra table.
 * The partial unique index guarantees one active request per slot and tutee.
 */
#[ORM\Entity(repositoryClass: TutoringRequestRepository::class)]
#[ORM\UniqueConstraint(
    name: 'uniq_active_request_per_slot',
    columns: ['slot_id', 'tutee_id'],
    // Written exactly as PostgreSQL 18 normalizes it, so Doctrine sees no difference.
    options: ['where' => "((status)::text = ANY (ARRAY[('pending'::character varying)::text, ('accepted'::character varying)::text]))"],
)]
#[ORM\Index(columns: ['tutor_id', 'status'])]
#[ORM\Index(columns: ['tutee_id', 'status'])]
class TutoringRequest
{
    public const MESSAGE_MAX = 500;
    /** A request is about a few precise notions, not the whole program. */
    public const NOTIONS_MAX = 5;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private TutoringSlot $slot;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Subject $subject;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $tutee;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $tutor;

    /** Optional since the notions exist: empty string when the tutee only picked notions. */
    #[ORM\Column(type: Types::TEXT)]
    private string $message;

    /** @var Collection<int, Notion> what the tutee wants to work on, from the subject's shared list */
    #[ORM\ManyToMany(targetEntity: Notion::class)]
    #[ORM\JoinTable(name: 'tutoring_request_notion')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'RESTRICT')]
    #[ORM\OrderBy(['name' => 'ASC'])]
    private Collection $notions;

    #[ORM\Column(length: 16, enumType: RequestStatus::class)]
    private RequestStatus $status = RequestStatus::Pending;

    /** Optional place given by the tutor when accepting (default: the slot room). */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $place = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $reason = null;

    /** tutee, tutor, admin or system */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $cancelledBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $answeredAt = null;

    /** Emails sent to the tutor to fill the session report (0, 1 or 2). */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $reportReminders = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reportRemindedAt = null;

    /** @param list<Notion> $notions */
    public function __construct(TutoringSlot $slot, Subject $subject, User $tutee, User $tutor, string $message, array $notions = [])
    {
        $this->slot = $slot;
        $this->subject = $subject;
        $this->tutee = $tutee;
        $this->tutor = $tutor;
        $this->message = mb_substr(trim($message), 0, self::MESSAGE_MAX);
        $this->notions = new ArrayCollection(array_values($notions));
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSlot(): TutoringSlot
    {
        return $this->slot;
    }

    public function getSubject(): Subject
    {
        return $this->subject;
    }

    public function getTutee(): User
    {
        return $this->tutee;
    }

    public function getTutor(): User
    {
        return $this->tutor;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    /** @return Collection<int, Notion> */
    public function getNotions(): Collection
    {
        return $this->notions;
    }

    public function getStatus(): RequestStatus
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return RequestStatus::Pending === $this->status;
    }

    public function isAccepted(): bool
    {
        return RequestStatus::Accepted === $this->status;
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    public function getPlace(): ?string
    {
        return $this->place;
    }

    /** Where the session happens: the tutor's place, else the slot room. */
    public function getEffectivePlace(): ?string
    {
        return $this->place ?? $this->slot->getRoom();
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getCancelledBy(): ?string
    {
        return $this->cancelledBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getAnsweredAt(): ?\DateTimeImmutable
    {
        return $this->answeredAt;
    }

    /** A session that took place: accepted (or done) and its slot is over. */
    public function isPastSession(\DateTimeImmutable $now): bool
    {
        return in_array($this->status, [RequestStatus::Accepted, RequestStatus::Done], true)
            && !$this->slot->isCancelled()
            && $this->slot->isOver($now);
    }

    public function getReportReminders(): int
    {
        return $this->reportReminders;
    }

    public function getReportRemindedAt(): ?\DateTimeImmutable
    {
        return $this->reportRemindedAt;
    }

    public function markReportReminded(\DateTimeImmutable $now): void
    {
        ++$this->reportReminders;
        $this->reportRemindedAt = $now;
    }

    public function involves(User $user): bool
    {
        return $this->tutee === $user || $this->tutor === $user;
    }

    public function accept(\DateTimeImmutable $now, ?string $place): void
    {
        $place = trim((string) $place);
        $this->status = RequestStatus::Accepted;
        $this->answeredAt = $now;
        $this->place = '' === $place ? null : mb_substr($place, 0, 120);
    }

    public function decline(\DateTimeImmutable $now, ?string $reason): void
    {
        $this->status = RequestStatus::Declined;
        $this->answeredAt = $now;
        $this->setReason($reason);
    }

    public function cancel(string $by, ?string $reason): void
    {
        $this->status = RequestStatus::Cancelled;
        $this->cancelledBy = $by;
        $this->setReason($reason);
    }

    public function expire(): void
    {
        $this->status = RequestStatus::Expired;
        $this->cancelledBy = 'system';
    }

    public function complete(): void
    {
        $this->status = RequestStatus::Done;
    }

    private function setReason(?string $reason): void
    {
        $reason = trim((string) $reason);
        $this->reason = '' === $reason ? null : mb_substr($reason, 0, 200);
    }
}
