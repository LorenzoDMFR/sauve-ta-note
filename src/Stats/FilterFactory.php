<?php

namespace App\Stats;

use App\Repository\SubjectRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/** Reads the filter of the admin pages from the query string (?period=…&from=…&to=…&subject=…). */
final class FilterFactory
{
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly SubjectRepository $subjects,
        private readonly string $appTimezone,
    ) {
    }

    public function fromRequest(Request $request, bool $withSubject = true): Filter
    {
        $query = $request->query;
        $period = $this->period($query->get('period'), $query->get('from'), $query->get('to'));
        $subject = $withSubject && $query->getInt('subject') > 0 ? $this->subjects->find($query->getInt('subject')) : null;

        return new Filter($period, $subject);
    }

    public function period(?string $key = null, ?string $from = null, ?string $to = null): Period
    {
        return Period::resolve($key, $from, $to, $this->clock->now(), $this->appTimezone);
    }
}
