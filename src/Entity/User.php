<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A student, member of one class. A tutor is simply a user with tutor subjects.
 * There is no password: people sign in with a code sent by email.
 *
 * Roles: a school admin ($isAdmin) manages every class; a class admin manages
 * only the classes in $administeredClasses.
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, EquatableInterface
{
    public const MAX_SEATS = 3;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    private string $email;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank(message: 'Le prénom est obligatoire.')]
    #[Assert\Length(max: 80)]
    private string $firstName = '';

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
    #[Assert\Length(max: 80)]
    private string $lastName = '';

    /** School admin: creates classes, names their admins, sees everything. */
    #[ORM\Column]
    private bool $isAdmin = false;

    /** The class of the student (null for staff who only administer classes). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?SchoolClass $schoolClass = null;

    /** @var Collection<int, SchoolClass> classes this user administers */
    #[ORM\ManyToMany(targetEntity: SchoolClass::class, inversedBy: 'admins')]
    #[ORM\JoinTable(name: 'class_admin')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $administeredClasses;

    /** False when an admin suspends the account. */
    #[ORM\Column]
    private bool $isActive = true;

    #[ORM\Column]
    private bool $onboarded = false;

    #[ORM\Column(length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $bio = null;

    /** How many tutees this tutor accepts at the same time on one slot. */
    #[ORM\Column(type: Types::SMALLINT)]
    #[Assert\Range(min: 1, max: self::MAX_SEATS)]
    private int $seatsPerSlot = 1;

    #[ORM\Column]
    private bool $isPaused = false;

    #[ORM\Column]
    private bool $notifyNewRequest = true;

    #[ORM\Column]
    private bool $notifyAnswers = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $notifyReports = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, Subject> */
    #[ORM\ManyToMany(targetEntity: Subject::class)]
    #[ORM\JoinTable(name: 'user_tutor_subject')]
    #[ORM\OrderBy(['name' => 'ASC'])]
    private Collection $tutorSubjects;

    /** @var Collection<int, TutoringSlot> slots where this tutor said "not available" */
    #[ORM\ManyToMany(targetEntity: TutoringSlot::class)]
    #[ORM\JoinTable(name: 'user_unavailable_slot')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $unavailableSlots;

    public function __construct(string $email)
    {
        $this->email = mb_strtolower(trim($email));
        $this->createdAt = new \DateTimeImmutable();
        $this->tutorSubjects = new ArrayCollection();
        $this->unavailableSlots = new ArrayCollection();
        $this->administeredClasses = new ArrayCollection();
        [$this->firstName, $this->lastName] = self::guessNamesFromEmail($this->email);
    }

    /** "lorenzo.de-macedo@..." gives ["Lorenzo", "De Macedo"]. */
    public static function guessNamesFromEmail(string $email): array
    {
        $local = explode('@', $email)[0];
        $parts = explode('.', $local, 2);
        $format = static fn (string $s): string => mb_convert_case(str_replace(['-', '_'], ' ', $s), MB_CASE_TITLE);

        return [$format($parts[0]), isset($parts[1]) ? $format($parts[1]) : ''];
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /** ROLE_ADMIN = school admin, ROLE_CLASS_ADMIN = can open the admin area (for its classes). */
    public function getRoles(): array
    {
        return match (true) {
            $this->isAdmin => ['ROLE_USER', 'ROLE_CLASS_ADMIN', 'ROLE_ADMIN'],
            !$this->administeredClasses->isEmpty() => ['ROLE_USER', 'ROLE_CLASS_ADMIN'],
            default => ['ROLE_USER'],
        };
    }

    public function eraseCredentials(): void
    {
        // No credentials are stored on the user.
    }

    /**
     * Called on every request with the user reloaded from the database: a
     * suspended account, or a change of roles, ends the session at once.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $user->isActive()
            && $user->getUserIdentifier() === $this->getUserIdentifier()
            && $user->getRoles() === $this->getRoles();
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(?string $firstName): static
    {
        $this->firstName = trim((string) $firstName);

        return $this;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function setLastName(?string $lastName): static
    {
        $this->lastName = trim((string) $lastName);

        return $this;
    }

    public function getFullName(): string
    {
        return trim($this->firstName.' '.$this->lastName);
    }

    public function getInitials(): string
    {
        return mb_strtoupper(mb_substr($this->firstName, 0, 1).mb_substr($this->lastName, 0, 1));
    }

    /** School admin. */
    public function isAdmin(): bool
    {
        return $this->isAdmin;
    }

    public function getSchoolClass(): ?SchoolClass
    {
        return $this->schoolClass;
    }

    /**
     * Puts the student in a class. Tutor subjects belong to a class:
     * the ones of another class are removed.
     */
    public function moveToClass(?SchoolClass $schoolClass): static
    {
        $this->schoolClass = $schoolClass;
        foreach ($this->tutorSubjects->toArray() as $subject) {
            if ($subject->getSchoolClass() !== $schoolClass) {
                $this->tutorSubjects->removeElement($subject);
            }
        }

        return $this;
    }

    /** Setter used by the admin form: same as moveToClass(). */
    public function setSchoolClass(?SchoolClass $schoolClass): static
    {
        return $this->moveToClass($schoolClass);
    }

    /** @return Collection<int, SchoolClass> */
    public function getAdministeredClasses(): Collection
    {
        return $this->administeredClasses;
    }

    public function addAdministeredClass(SchoolClass $schoolClass): static
    {
        if (!$this->administeredClasses->contains($schoolClass)) {
            $this->administeredClasses->add($schoolClass);
            $schoolClass->addAdmin($this);
        }

        return $this;
    }

    public function removeAdministeredClass(SchoolClass $schoolClass): static
    {
        if ($this->administeredClasses->removeElement($schoolClass)) {
            $schoolClass->removeAdmin($this);
        }

        return $this;
    }

    /** Can open the admin area: school admin, or admin of at least one class. */
    public function isClassAdmin(): bool
    {
        return $this->isAdmin || !$this->administeredClasses->isEmpty();
    }

    /** Can manage this class (slots, class list, subjects, follow-up). */
    public function isAdminOf(?SchoolClass $schoolClass): bool
    {
        return null !== $schoolClass && ($this->isAdmin || $this->administeredClasses->contains($schoolClass));
    }

    /** Can look at this class: its members and its admins. */
    public function canSee(?SchoolClass $schoolClass): bool
    {
        return null !== $schoolClass && ($this->schoolClass === $schoolClass || $this->isAdminOf($schoolClass));
    }

    public function setIsAdmin(bool $isAdmin): static
    {
        $this->isAdmin = $isAdmin;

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

    public function isOnboarded(): bool
    {
        return $this->onboarded;
    }

    public function setOnboarded(bool $onboarded): static
    {
        $this->onboarded = $onboarded;

        return $this;
    }

    public function getBio(): ?string
    {
        return $this->bio;
    }

    public function setBio(?string $bio): static
    {
        $bio = trim((string) $bio);
        $this->bio = '' === $bio ? null : $bio;

        return $this;
    }

    public function getSeatsPerSlot(): int
    {
        return $this->seatsPerSlot;
    }

    public function setSeatsPerSlot(int $seatsPerSlot): static
    {
        $this->seatsPerSlot = max(1, min(self::MAX_SEATS, $seatsPerSlot));

        return $this;
    }

    public function isPaused(): bool
    {
        return $this->isPaused;
    }

    public function setIsPaused(bool $isPaused): static
    {
        $this->isPaused = $isPaused;

        return $this;
    }

    public function wantsNewRequestEmails(): bool
    {
        return $this->notifyNewRequest;
    }

    public function setNotifyNewRequest(bool $notify): static
    {
        $this->notifyNewRequest = $notify;

        return $this;
    }

    public function wantsAnswerEmails(): bool
    {
        return $this->notifyAnswers;
    }

    public function setNotifyAnswers(bool $notify): static
    {
        $this->notifyAnswers = $notify;

        return $this;
    }

    public function wantsReportEmails(): bool
    {
        return $this->notifyReports;
    }

    public function setNotifyReports(bool $notify): static
    {
        $this->notifyReports = $notify;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @return Collection<int, Subject> */
    public function getTutorSubjects(): Collection
    {
        return $this->tutorSubjects;
    }

    public function isTutor(): bool
    {
        return !$this->tutorSubjects->isEmpty();
    }

    public function teaches(Subject $subject): bool
    {
        return $this->tutorSubjects->contains($subject);
    }

    /** Only subjects of the student's own class can be taught: others are ignored. */
    public function addTutorSubject(Subject $subject): static
    {
        if ($subject->getSchoolClass() !== $this->schoolClass) {
            return $this;
        }
        if (!$this->tutorSubjects->contains($subject)) {
            $this->tutorSubjects->add($subject);
        }

        return $this;
    }

    public function removeTutorSubject(Subject $subject): static
    {
        $this->tutorSubjects->removeElement($subject);

        return $this;
    }

    /** @return Collection<int, TutoringSlot> */
    public function getUnavailableSlots(): Collection
    {
        return $this->unavailableSlots;
    }

    public function isUnavailableOn(TutoringSlot $slot): bool
    {
        return $this->unavailableSlots->contains($slot);
    }

    public function toggleUnavailable(TutoringSlot $slot): bool
    {
        if ($this->unavailableSlots->contains($slot)) {
            $this->unavailableSlots->removeElement($slot);

            return false;
        }
        $this->unavailableSlots->add($slot);

        return true;
    }

    public function __toString(): string
    {
        return $this->getFullName() ?: $this->email;
    }
}
