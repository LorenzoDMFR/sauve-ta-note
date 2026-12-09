<?php

namespace App\Entity;

use App\Repository\AdminLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One line of the admin history: who did what, when, in which class.
 * The names are copied: the line stays readable after an account is deleted.
 * Kept one year (app:housekeeping).
 */
#[ORM\Entity(repositoryClass: AdminLogRepository::class)]
#[ORM\Table(name: 'admin_log')]
#[ORM\Index(columns: ['created_at'])]
#[ORM\Index(columns: ['school_class_id', 'created_at'])]
class AdminLog
{
    /** What each action means, for the history page. */
    public const ACTIONS = [
        'slot.created' => 'Créneau créé',
        'slot.room_changed' => 'Salle changée',
        'slot.cancelled' => 'Créneau supprimé',
        'slot.kept' => 'Créneau gardé malgré un cours',
        'class.created' => 'Classe créée',
        'class.updated' => 'Classe modifiée',
        'user.updated' => 'Compte modifié',
        'admin.promoted' => 'Admin nommé',
        'subject.created' => 'Matière créée',
        'subject.updated' => 'Matière modifiée',
        'email.created' => 'Adresse ajoutée',
        'email.updated' => 'Adresse modifiée',
        'email.deleted' => 'Adresse retirée',
        'emails.imported' => 'Liste importée',
        'planning.synced' => 'Planning relu',
        'notion.renamed' => 'Notion renommée',
        'notion.merged' => 'Notions fusionnées',
        'notion.archived' => 'Notion archivée',
        'notion.deleted' => 'Notion supprimée',
        'notion.restored' => 'Notion proposée de nouveau',
        'export.sessions' => 'Export des séances',
        'export.attestation' => 'Attestation générée',
        'export.review' => 'Bilan généré',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $actor;

    #[ORM\Column(length: 160)]
    private string $actorName;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?SchoolClass $schoolClass;

    #[ORM\Column(length: 40)]
    private string $action;

    #[ORM\Column(length: 255)]
    private string $summary;

    /** @var ?array<string, mixed> changed fields ("before" / "after") or figures */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $details;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param ?array<string, mixed> $details */
    public function __construct(?User $actor, string $action, string $summary, ?SchoolClass $schoolClass = null, ?array $details = null, ?\DateTimeImmutable $createdAt = null)
    {
        $this->actor = $actor;
        $this->actorName = null !== $actor ? mb_substr($actor->getFullName().' ('.$actor->getEmail().')', 0, 160) : 'Commande sur le serveur';
        $this->action = $action;
        $this->summary = mb_substr($summary, 0, 255);
        $this->schoolClass = $schoolClass;
        $this->details = [] === $details ? null : $details;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getActor(): ?User
    {
        return $this->actor;
    }

    public function getActorName(): string
    {
        return $this->actorName;
    }

    public function getSchoolClass(): ?SchoolClass
    {
        return $this->schoolClass;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getActionLabel(): string
    {
        return self::ACTIONS[$this->action] ?? $this->action;
    }

    public function getSummary(): string
    {
        return $this->summary;
    }

    /** @return ?array<string, mixed> */
    public function getDetails(): ?array
    {
        return $this->details;
    }

    /** The details as readable lines, for the history page. */
    public function getDetailsText(): string
    {
        if (null === $this->details) {
            return '';
        }
        $lines = [];
        foreach ($this->details as $field => $value) {
            $lines[] = is_array($value) && array_key_exists('before', $value)
                ? sprintf('%s : %s → %s', $field, self::text($value['before']), self::text($value['after']))
                : sprintf('%s : %s', $field, self::text($value));
        }

        return implode("\n", $lines);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            null === $value, '' === $value => '—',
            is_bool($value) => $value ? 'oui' : 'non',
            is_array($value) => [] === $value ? '—' : implode(', ', array_map(self::text(...), $value)),
            default => (string) $value,
        };
    }
}
