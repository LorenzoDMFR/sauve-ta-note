<?php

namespace App\Stats;

use App\Entity\Subject;

/** What the admin pages show: a period, and optionally a single subject. */
final class Filter
{
    public function __construct(
        public readonly Period $period,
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

    /** The same subject over the previous period, for the trends; null for "everything". */
    public function previous(): ?self
    {
        $previous = $this->period->previous();

        return null === $previous ? null : new self($previous, $this->subject);
    }

    /** @return array<string, string|int> query parameters that give this filter back */
    public function query(): array
    {
        return $this->period->query() + (null !== $this->subject ? ['subject' => (int) $this->subject->getId()] : []);
    }
}
