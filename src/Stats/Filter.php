<?php

namespace App\Stats;

use App\Entity\SchoolClass;
use App\Entity\Subject;

/**
 * What the admin pages show: a period, the classes in scope (the ones the admin
 * manages), optionally one of them, and optionally one subject.
 */
final class Filter
{
    /**
     * @param list<SchoolClass> $classes classes the admin can see
     */
    public function __construct(
        public readonly Period $period,
        public readonly array $classes,
        public readonly ?SchoolClass $schoolClass = null,
        public readonly ?Subject $subject = null,
    ) {
    }

    public function from(): ?\DateTimeImmutable
    {
        return $this->period->from;
    }

    public function to(): ?\DateTimeImmutable
    {
        return $this->period->to;
    }

    /** @return list<SchoolClass> the class picked, or every class in scope */
    public function shownClasses(): array
    {
        return null !== $this->schoolClass ? [$this->schoolClass] : $this->classes;
    }

    /** @return list<int> */
    public function classIds(): array
    {
        return array_map(static fn (SchoolClass $c): int => (int) $c->getId(), $this->shownClasses());
    }

    /** Several classes on the same page: labels then mention the class ("Langage C · FISA3A"). */
    public function isMultiClass(): bool
    {
        return count($this->shownClasses()) > 1;
    }

    /** The same classes and subject over the previous period, for the trends; null for "everything". */
    public function previous(): ?self
    {
        $previous = $this->period->previous();

        return null === $previous ? null : new self($previous, $this->classes, $this->schoolClass, $this->subject);
    }

    /** @return array<string, string|int> query parameters that give this filter back */
    public function query(): array
    {
        return $this->period->query()
            + (null !== $this->schoolClass ? ['class' => (int) $this->schoolClass->getId()] : [])
            + (null !== $this->subject ? ['subject' => (int) $this->subject->getId()] : []);
    }
}
