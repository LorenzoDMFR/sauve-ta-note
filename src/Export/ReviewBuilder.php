<?php

namespace App\Export;

use App\Entity\SchoolClass;
use App\Report\FollowUp;
use App\Report\SessionCriteria;
use App\Stats\Filter;
use App\Stats\Period;
use App\Stats\Trend;
use App\Stats\TutoringStats;
use Psr\Clock\ClockInterface;

/**
 * Semester review of a class, for the school administration: activity, subjects,
 * tutors, notions, what needs attention. The tutees helped are counted, never named.
 */
final class ReviewBuilder
{
    public function __construct(
        private readonly FollowUp $followUp,
        private readonly TutoringStats $stats,
        private readonly ClockInterface $clock,
        private readonly string $appTimezone,
    ) {
    }

    /**
     * The semesters of a class (its school year) that have started.
     *
     * @return list<Period>
     */
    public function semestersOf(SchoolClass $schoolClass): array
    {
        $start = (int) substr($schoolClass->getSchoolYear(), 0, 4);
        $now = $this->clock->now();

        return array_values(array_filter(
            [Period::semester($start, 1, $this->appTimezone), Period::semester($start, 2, $this->appTimezone)],
            static fn (Period $p): bool => null !== $p->from && $p->from <= $now,
        ));
    }

    public function semester(SchoolClass $schoolClass, int $number): Period
    {
        return Period::semester((int) substr($schoolClass->getSchoolYear(), 0, 4), $number, $this->appTimezone);
    }

    /** Key figures only (list of the reviews page). */
    public function figures(SchoolClass $schoolClass, Period $period): array
    {
        return $this->followUp->summary(SessionCriteria::fromFilter(new Filter($period, [$schoolClass], $schoolClass)));
    }

    public function build(SchoolClass $schoolClass, Period $period): array
    {
        $filter = new Filter($period, [$schoolClass], $schoolClass);
        $criteria = SessionCriteria::fromFilter($filter);
        $summary = $this->followUp->summary($criteria);
        $previous = $this->followUp->summary(SessionCriteria::fromFilter($filter->previous()));
        $hasPrevious = $previous['sessions'] > 0;
        $requests = $this->stats->summary($filter);

        $minutes = $this->followUp->minutesBySubject($criteria, true);
        $subjects = [];
        foreach ($this->stats->bySubject($filter) as $row) {
            if (0 === $row['requests'] && 0 === $row['tutors']) {
                continue;
            }
            $subjects[] = $row + ['minutes' => $minutes[$row['subject']] ?? 0];
        }
        usort($subjects, static fn (array $a, array $b): int => [$b['minutes'], $b['requests']] <=> [$a['minutes'], $a['requests']]);

        $tutors = array_values(array_filter($this->followUp->byTutor($criteria), static fn (array $t): bool => $t['sessions'] > 0));
        $weeks = $this->followUp->weekly($criteria, true);
        $alerts = $this->followUp->alerts($criteria);
        $tz = new \DateTimeZone($this->appTimezone);

        return [
            'schoolClass' => $schoolClass,
            'period' => $period,
            'from' => $period->from?->setTimezone($tz),
            'to' => $period->to?->modify('-1 second')->setTimezone($tz),
            'generatedAt' => $this->clock->now()->setTimezone($tz),
            'summary' => $summary,
            'requests' => $requests,
            'trends' => [
                'minutes' => $hasPrevious ? Trend::compare($summary['tutorMinutes'], $previous['tutorMinutes'], 'minutes') : null,
                'sessions' => $hasPrevious ? Trend::compare($summary['sessions'], $previous['sessions']) : null,
                'tutees' => $hasPrevious ? Trend::compare($summary['tutees'], $previous['tutees']) : null,
                'fillRate' => $hasPrevious ? Trend::compare($summary['fillRate'], $previous['fillRate'], 'percent') : null,
            ],
            'subjects' => $subjects,
            'maxSubjectMinutes' => max([1, ...array_column($subjects, 'minutes')]),
            'tutors' => $tutors,
            'maxTutorMinutes' => max([1, ...array_column($tutors, 'minutes')]),
            'notions' => $this->followUp->notions($criteria),
            'weeks' => $weeks,
            'maxWeekMinutes' => max([1, ...array_column($weeks, 'minutes')]),
            'withoutTutor' => $this->stats->subjectsWithoutTutor($filter),
            'lateReports' => array_sum(array_column($alerts['lateReports'], 'count')),
            'repeatedAbsences' => count($alerts['absences']),
        ];
    }
}
