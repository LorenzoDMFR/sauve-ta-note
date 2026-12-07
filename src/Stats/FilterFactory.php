<?php

namespace App\Stats;

use App\Entity\SchoolClass;
use App\Repository\SchoolClassRepository;
use App\Repository\SubjectRepository;
use App\School\ClassContext;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the filter of the admin pages from the query string
 * (?period=…&from=…&to=…&class=…&subject=…). The scope is always limited to the
 * classes the connected admin manages, whatever the URL says.
 */
final class FilterFactory
{
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly ClassContext $context,
        private readonly SchoolClassRepository $classes,
        private readonly SubjectRepository $subjects,
        private readonly string $appTimezone,
    ) {
    }

    public function fromRequest(Request $request, bool $withSubject = true): Filter
    {
        $query = $request->query;
        $period = $this->period($query->get('period'), $query->get('from'), $query->get('to'));
        $scope = $this->context->managed();

        $schoolClass = null;
        if ($query->getInt('class') > 0) {
            $wanted = $this->classes->find($query->getInt('class'));
            $schoolClass = in_array($wanted, $scope, true) ? $wanted : null;
        } elseif (1 === count($scope)) {
            $schoolClass = $scope[0];
        }

        $subject = null;
        if ($withSubject && $query->getInt('subject') > 0) {
            $wanted = $this->subjects->find($query->getInt('subject'));
            $shown = null !== $schoolClass ? [$schoolClass] : $scope;
            $subject = null !== $wanted && in_array($wanted->getSchoolClass(), $shown, true) ? $wanted : null;
        }

        return new Filter($period, $scope, $schoolClass, $subject);
    }

    /** @param list<SchoolClass> $classes */
    public function forClasses(array $classes, string $periodKey, ?SchoolClass $schoolClass = null): Filter
    {
        return new Filter($this->period($periodKey), $classes, $schoolClass);
    }

    public function period(?string $key = null, ?string $from = null, ?string $to = null): Period
    {
        return Period::resolve($key, $from, $to, $this->clock->now(), $this->appTimezone);
    }
}
