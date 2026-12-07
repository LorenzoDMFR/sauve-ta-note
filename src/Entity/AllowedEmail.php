<?php

namespace App\Entity;

use App\Repository\AllowedEmailRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The class lists: only these addresses can create an account, and the
 * address decides the class of the student. An address is in one class only.
 */
#[ORM\Entity(repositoryClass: AllowedEmailRepository::class)]
#[UniqueEntity('email', message: 'Cette adresse est déjà dans la liste.')]
class AllowedEmail
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    private string $email = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull(message: 'Choisis la classe.')]
    private ?SchoolClass $schoolClass = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $email = '', ?SchoolClass $schoolClass = null)
    {
        $this->setEmail($email);
        $this->schoolClass = $schoolClass;
        $this->createdAt = new \DateTimeImmutable();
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

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = mb_strtolower(trim((string) $email));

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function __toString(): string
    {
        return $this->email;
    }
}
