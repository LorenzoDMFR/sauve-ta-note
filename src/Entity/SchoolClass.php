<?php

namespace App\Entity;

use App\Repository\SchoolClassRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A class for one school year ("FISA3C 2026-2027"). Everything lives inside a
 * class: its timetable, slots, subjects (and their notions), students and tutors.
 * Nothing crosses from one class to another. At the start of a new year, new
 * classes are created and the old ones are archived (read only).
 */
#[ORM\Entity(repositoryClass: SchoolClassRepository::class)]
#[ORM\Table(name: 'school_class')]
#[ORM\UniqueConstraint(name: 'uniq_class_name_year', columns: ['name', 'school_year'])]
#[UniqueEntity(fields: ['name', 'schoolYear'], message: 'Cette classe existe déjà pour cette année scolaire.')]
class SchoolClass
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 40)]
    #[Assert\NotBlank(message: 'Le nom de la classe est obligatoire.')]
    #[Assert\Length(max: 40)]
    private string $name = '';

    /** "2026-2027" */
    #[ORM\Column(length: 9)]
    #[Assert\Regex(pattern: '/^\d{4}-\d{4}$/', message: 'Année scolaire au format 2026-2027.')]
    private string $schoolYear = '';

    /** Timetable feed of the class (a secret: never shown in full). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Regex(pattern: '#^(https://|file://)#', message: 'L’adresse du flux doit commencer par https://.')]
    private ?string $planningIcsUrl = null;

    /** An archived class is read only: no new slot, no new request. */
    #[ORM\Column(options: ['default' => false])]
    private bool $isArchived = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Embedded(class: SyncState::class, columnPrefix: 'sync_')]
    private SyncState $sync;

    /** @var Collection<int, User> class admins (school admins see every class anyway) */
    #[ORM\ManyToMany(targetEntity: User::class, mappedBy: 'administeredClasses')]
    #[ORM\OrderBy(['lastName' => 'ASC'])]
    private Collection $admins;

    public function __construct(string $name = '', string $schoolYear = '')
    {
        $this->name = trim($name);
        $this->schoolYear = trim($schoolYear);
        $this->createdAt = new \DateTimeImmutable();
        $this->sync = new SyncState();
        $this->admins = new ArrayCollection();
    }

    /** School year of a date: it starts on 1 September ("2026-2027" from September 2026 to August 2027). */
    public static function schoolYearOf(\DateTimeImmutable $date): string
    {
        $year = (int) $date->format('n') >= 9 ? (int) $date->format('Y') : (int) $date->format('Y') - 1;

        return sprintf('%d-%d', $year, $year + 1);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(?string $name): static
    {
        $this->name = mb_strtoupper(trim((string) $name));

        return $this;
    }

    public function getSchoolYear(): string
    {
        return $this->schoolYear;
    }

    public function setSchoolYear(?string $schoolYear): static
    {
        $this->schoolYear = trim((string) $schoolYear);

        return $this;
    }

    /** "FISA3C 2026-2027" */
    public function getLabel(): string
    {
        return trim($this->name.' '.$this->schoolYear);
    }

    public function getPlanningIcsUrl(): ?string
    {
        return $this->planningIcsUrl;
    }

    public function setPlanningIcsUrl(?string $url): static
    {
        $url = trim((string) $url);
        $this->planningIcsUrl = '' === $url ? null : $url;

        return $this;
    }

    public function hasPlanningFeed(): bool
    {
        return null !== $this->planningIcsUrl;
    }

    public function isArchived(): bool
    {
        return $this->isArchived;
    }

    public function setIsArchived(bool $isArchived): static
    {
        $this->isArchived = $isArchived;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getSync(): SyncState
    {
        return $this->sync;
    }

    /** @return Collection<int, User> */
    public function getAdmins(): Collection
    {
        return $this->admins;
    }

    public function addAdmin(User $user): static
    {
        if (!$this->admins->contains($user)) {
            $this->admins->add($user);
            $user->addAdministeredClass($this);
        }

        return $this;
    }

    public function removeAdmin(User $user): static
    {
        if ($this->admins->removeElement($user)) {
            $user->removeAdministeredClass($this);
        }

        return $this;
    }

    public function __toString(): string
    {
        return $this->getLabel();
    }
}
