<?php

namespace App\Report;

use App\Entity\User;
use App\Stats\Filter;

/**
 * Which past sessions to count: classes, dates (start included, end excluded),
 * subject, tutor, tutee. Null means "no restriction".
 */
final class SessionCriteria
{
    /**
     * @param ?list<int> $classIds
     */
    public function __construct(
        public readonly ?array $classIds = null,
        public readonly ?\DateTimeImmutable $from = null,
        public readonly ?\DateTimeImmutable $to = null,
        public readonly ?int $subjectId = null,
        public readonly ?int $tutorId = null,
        public readonly ?int $tuteeId = null,
    ) {
    }

    public static function fromFilter(Filter $filter, ?User $tutor = null, ?User $tutee = null): self
    {
        return new self(
            $filter->classIds(),
            $filter->from(),
            $filter->to(),
            $filter->subject?->getId(),
            $tutor?->getId(),
            $tutee?->getId(),
        );
    }

    /** Every session of one person, whatever the class (their own pages). */
    public static function forPerson(?User $tutor = null, ?User $tutee = null): self
    {
        return new self(tutorId: $tutor?->getId(), tuteeId: $tutee?->getId());
    }
}
