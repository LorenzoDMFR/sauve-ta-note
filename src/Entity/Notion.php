<?php

namespace App\Entity;

use App\Repository\NotionRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\String\UnicodeString;

/**
 * A notion of a subject ("Pointeurs", "Loi binomiale"...). The list is shared:
 * tutors of the subject build it together and pick from it in their reports.
 *
 * Two notions of the same subject cannot have the same normalized key
 * (unique index), so "Les pointeurs" and "pointeur" are one notion.
 */
#[ORM\Entity(repositoryClass: NotionRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_notion_subject_key', columns: ['subject_id', 'normalized_key'])]
class Notion
{
    public const NAME_MIN = 2;
    public const NAME_MAX = 80;

    /** Small words left out of the key: "Loi de Bernoulli" = "loi Bernoulli". */
    private const STOP_WORDS = ['le', 'la', 'les', 'l', 'un', 'une', 'des', 'du', 'de', 'd', 'et', 'a', 'au', 'aux', 'en', 'sur', 'pour', 'avec', 'the', 'of', 'and'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Subject $subject;

    #[ORM\Column(length: self::NAME_MAX)]
    private string $name;

    #[ORM\Column(length: 120)]
    private string $normalizedKey;

    /** Hidden from the choices, kept on the reports that use it. */
    #[ORM\Column(options: ['default' => false])]
    private bool $isArchived = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Subject $subject, string $name, ?User $createdBy = null)
    {
        $this->subject = $subject;
        $this->rename($name);
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    /**
     * The key used to spot duplicates: lower case, no accents, no punctuation,
     * no small words, no plural "s"/"x", words sorted.
     * "Les listes chaînées" and "liste chainée" both give "chainee liste".
     */
    public static function normalize(string $name): string
    {
        $text = (new UnicodeString($name))->ascii()->lower()->toString();
        $words = preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $kept = [];
        foreach ($words as $word) {
            if (in_array($word, self::STOP_WORDS, true)) {
                continue;
            }
            if (strlen($word) > 3 && in_array($word[-1], ['s', 'x'], true)) {
                $word = substr($word, 0, -1);
            }
            $kept[$word] = true;
        }
        if ([] === $kept) {
            // Only small words ("de la"): keep them rather than an empty key.
            $kept = array_fill_keys($words, true);
        }
        $kept = array_keys($kept);
        sort($kept, SORT_STRING);

        return substr(implode(' ', $kept), 0, 120);
    }

    /** "  pointeurs   de fonction " gives "Pointeurs de fonction". */
    public static function clean(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSubject(): Subject
    {
        return $this->subject;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = mb_substr(self::clean($name), 0, self::NAME_MAX);
        $this->normalizedKey = self::normalize($this->name);
    }

    public function getNormalizedKey(): string
    {
        return $this->normalizedKey;
    }

    public function isArchived(): bool
    {
        return $this->isArchived;
    }

    public function setArchived(bool $archived): void
    {
        $this->isArchived = $archived;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
