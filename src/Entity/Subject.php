<?php

namespace App\Entity;

use App\Repository\SubjectRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/** A subject of one class (each class has its own subjects, hence its own notion lists). */
#[ORM\Entity(repositoryClass: SubjectRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_subject_class_name', columns: ['school_class_id', 'name'])]
#[UniqueEntity(fields: ['schoolClass', 'name'], message: 'Cette matière existe déjà dans cette classe.')]
class Subject
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull(message: 'Choisis la classe.')]
    private ?SchoolClass $schoolClass = null;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    private string $name = '';

    /** Inactive subjects are hidden but kept for history. */
    #[ORM\Column]
    private bool $isActive = true;

    public function __construct(string $name = '', ?SchoolClass $schoolClass = null)
    {
        $this->name = trim($name);
        $this->schoolClass = $schoolClass;
    }

    public function getSchoolClass(): ?SchoolClass
    {
        return $this->schoolClass;
    }

    public function setSchoolClass(?SchoolClass $schoolClass): static
    {
        $this->schoolClass = $schoolClass;

        return $this;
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
        $this->name = trim((string) $name);

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
