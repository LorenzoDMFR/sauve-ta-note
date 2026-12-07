<?php

namespace App\Report;

use App\Entity\SessionReport;
use App\Entity\Subject;
use App\Entity\TutoringRequest;
use App\Entity\User;
use App\Repository\SessionReportRepository;
use App\Repository\TutoringRequestRepository;
use App\Repository\UserRepository;
use App\Stats\Filter;
use App\Stats\TutoringStats;
use Psr\Clock\ClockInterface;

/**
 * Follow-up of the tutoring for the admins: who gave how many hours, to whom,
 * which notions, and which reports are missing.
 *
 * Counting rules:
 * - a session = one tutee on one slot (one request), once the slot is over;
 * - its time = the length written in the report, 0 if the tutee was absent,
 *   the slot length while the report is missing;
 * - tutor time: a slot with several tutees counts once (the longest report).
 *
 * @phpstan-type Row array{request: TutoringRequest, report: ?SessionReport, minutes: int, state: string}
 */
final class FollowUp
{
    public function __construct(
        private readonly TutoringRequestRepository $requests,
        private readonly SessionReportRepository $reports,
        private readonly UserRepository $users,
        private readonly ClockInterface $clock,
        private readonly string $appTimezone,
    ) {
    }

    /**
     * Past sessions with their report. state: filled, absent or missing.
     *
     * @return list<Row>
     */
    public function sessions(?\DateTimeImmutable $from = null, ?User $tutor = null, ?User $tutee = null, ?\DateTimeImmutable $to = null, ?Subject $subject = null): array
    {
        $requests = $this->requests->findPastSessions($this->clock->now(), $from, $tutor, $tutee, $to, $subject);
        $reports = $this->reports->findByRequests($requests);

        $rows = [];
        foreach ($requests as $request) {
            $report = $reports[$request->getId()] ?? null;
            $rows[] = [
                'request' => $request,
                'report' => $report,
                'minutes' => $report?->getCountedMinutes() ?? $request->getSlot()->getDurationMinutes(),
                'state' => null === $report ? 'missing' : ($report->isTuteeAbsent() ? 'absent' : 'filled'),
            ];
        }

        return $rows;
    }

    /** @return list<Row> */
    public function forFilter(Filter $filter, ?User $tutor = null, ?User $tutee = null): array
    {
        return $this->sessions($filter->from(), $tutor, $tutee, $filter->to(), $filter->subject);
    }

    /**
     * @param list<Row> $rows
     *
     * @return array{sessions: int, tutorMinutes: int, tuteeMinutes: int, tutors: int, tutees: int, filled: int, absent: int, missing: int, fillRate: ?int}
     */
    public function summary(array $rows): array
    {
        $states = array_count_values(array_column($rows, 'state')) + ['filled' => 0, 'absent' => 0, 'missing' => 0];
        $count = count($rows);

        return [
            'sessions' => $count,
            'tutorMinutes' => self::tutorMinutes($rows),
            'tuteeMinutes' => array_sum(array_column($rows, 'minutes')),
            'tutors' => count(array_unique(array_map(static fn (array $r): int => $r['request']->getTutor()->getId(), $rows))),
            'tutees' => count(array_unique(array_map(static fn (array $r): int => $r['request']->getTutee()->getId(), $rows))),
            'filled' => $states['filled'],
            'absent' => $states['absent'],
            'missing' => $states['missing'],
            'fillRate' => $count > 0 ? (int) round(100 * ($count - $states['missing']) / $count) : null,
        ];
    }

    /**
     * One line per tutor: everyone who teaches a subject today, plus anyone
     * who gave a session in the period. Most hours first.
     *
     * @param list<Row> $rows
     *
     * @return list<array{user: User, sessions: int, tutees: int, minutes: int, missing: int, absent: int, fillRate: ?int, last: ?\DateTimeImmutable, subjects: list<string>}>
     */
    public function byTutor(array $rows, ?Subject $subject = null): array
    {
        $lines = [];
        foreach ($this->users->findBy([], ['lastName' => 'ASC', 'firstName' => 'ASC']) as $user) {
            if ($user->isTutor() && (null === $subject || $user->teaches($subject))) {
                $lines[$user->getId()] = self::emptyLine($user);
            }
        }

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['request']->getTutor()->getId()][] = $row;
        }
        foreach ($grouped as $id => $tutorRows) {
            $user = $tutorRows[0]['request']->getTutor();
            $line = $lines[$id] ?? self::emptyLine($user);
            $line['sessions'] = count($tutorRows);
            $line['tutees'] = count(array_unique(array_map(static fn (array $r): int => $r['request']->getTutee()->getId(), $tutorRows)));
            $line['minutes'] = self::tutorMinutes($tutorRows);
            $line['missing'] = count(array_filter($tutorRows, static fn (array $r): bool => 'missing' === $r['state']));
            $line['absent'] = count(array_filter($tutorRows, static fn (array $r): bool => 'absent' === $r['state']));
            $line['fillRate'] = (int) round(100 * (count($tutorRows) - $line['missing']) / count($tutorRows));
            $line['last'] = $tutorRows[0]['request']->getSlot()->getStartAt();
            $lines[$id] = $line;
        }

        $lines = array_values($lines);
        usort($lines, static fn (array $a, array $b): int => [$b['minutes'], $b['sessions'], $a['user']->getLastName()] <=> [$a['minutes'], $a['sessions'], $b['user']->getLastName()]);

        return $lines;
    }

    /**
     * One line per tutee who had at least one session in the period.
     *
     * @param list<Row> $rows
     *
     * @return list<array{user: User, sessions: int, minutes: int, absent: int, last: \DateTimeImmutable, subjects: array<string, int>}>
     */
    public function byTutee(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['request']->getTutee()->getId()][] = $row;
        }

        $lines = [];
        foreach ($grouped as $tuteeRows) {
            $lines[] = [
                'user' => $tuteeRows[0]['request']->getTutee(),
                'sessions' => count($tuteeRows),
                'minutes' => array_sum(array_column($tuteeRows, 'minutes')),
                'absent' => count(array_filter($tuteeRows, static fn (array $r): bool => 'absent' === $r['state'])),
                'last' => $tuteeRows[0]['request']->getSlot()->getStartAt(),
                'subjects' => self::minutesBySubject($tuteeRows, false),
            ];
        }
        usort($lines, static fn (array $a, array $b): int => [$b['minutes'], $a['user']->getLastName()] <=> [$a['minutes'], $b['user']->getLastName()]);

        return $lines;
    }

    /**
     * Minutes per subject. For a tutor, a slot counts once per subject.
     *
     * @param list<Row> $rows
     *
     * @return array<string, int> subject name => minutes, most first
     */
    public static function minutesBySubject(array $rows, bool $asTutor): array
    {
        $bySubject = [];
        if ($asTutor) {
            $perSlot = [];
            foreach ($rows as $row) {
                $key = $row['request']->getSubject()->getName().'|'.$row['request']->getSlot()->getId();
                $perSlot[$key] = max($perSlot[$key] ?? 0, $row['minutes']);
            }
            foreach ($perSlot as $key => $minutes) {
                $name = explode('|', $key)[0];
                $bySubject[$name] = ($bySubject[$name] ?? 0) + $minutes;
            }
        } else {
            foreach ($rows as $row) {
                $name = $row['request']->getSubject()->getName();
                $bySubject[$name] = ($bySubject[$name] ?? 0) + $row['minutes'];
            }
        }
        arsort($bySubject);

        return $bySubject;
    }

    /**
     * The notions per subject: asked when booking, and seen in the reports.
     * Most seen first, then most asked (asked but never seen: still to cover).
     *
     * @param list<Row> $rows
     *
     * @return list<array{subject: string, reports: int, notions: list<array{name: string, count: int, asked: int, tutees: int}>}>
     */
    public static function notions(array $rows): array
    {
        $subjects = [];
        foreach ($rows as $row) {
            $subject = $row['request']->getSubject()->getName();
            $tutee = $row['request']->getTutee()->getId();
            $hasReport = null !== $row['report'] && !$row['report']->isTuteeAbsent();
            if (!$hasReport && $row['request']->getNotions()->isEmpty()) {
                continue;
            }
            $subjects[$subject] ??= ['subject' => $subject, 'reports' => 0, 'notions' => []];
            foreach ($row['request']->getNotions() as $notion) {
                $n = &$subjects[$subject]['notions'][$notion->getName()];
                $n ??= ['name' => $notion->getName(), 'count' => 0, 'asked' => 0, 'tutees' => []];
                ++$n['asked'];
                $n['tutees'][$tutee] = true;
                unset($n);
            }
            if (!$hasReport) {
                continue;
            }
            ++$subjects[$subject]['reports'];
            foreach ($row['report']->getNotions() as $notion) {
                $n = &$subjects[$subject]['notions'][$notion->getName()];
                $n ??= ['name' => $notion->getName(), 'count' => 0, 'asked' => 0, 'tutees' => []];
                ++$n['count'];
                $n['tutees'][$tutee] = true;
                unset($n);
            }
        }

        $result = [];
        foreach ($subjects as $subject) {
            $notions = array_map(static fn (array $n): array => ['name' => $n['name'], 'count' => $n['count'], 'asked' => $n['asked'], 'tutees' => count($n['tutees'])], array_values($subject['notions']));
            usort($notions, static fn (array $a, array $b): int => [$b['count'], $b['asked'], $a['name']] <=> [$a['count'], $a['asked'], $b['name']]);
            $result[] = ['subject' => $subject['subject'], 'reports' => $subject['reports'], 'notions' => $notions];
        }
        usort($result, static fn (array $a, array $b): int => [$b['reports'], $a['subject']] <=> [$a['reports'], $b['subject']]);

        return $result;
    }

    /**
     * Tutoring time per week (Monday, school time), empty weeks included.
     * For a tutor, a slot with several tutees counts once.
     *
     * @param list<Row> $rows
     *
     * @return list<array{week: \DateTimeImmutable, minutes: int, sessions: int}>
     */
    public function weekly(array $rows, bool $asTutor, ?Filter $filter = null): array
    {
        $tz = new \DateTimeZone($this->appTimezone);
        $perSlot = [];
        $sessions = [];
        foreach ($rows as $row) {
            $week = $row['request']->getSlot()->getStartAt()->setTimezone($tz)->modify('monday this week')->format('Y-m-d');
            $key = $week.'|'.($asTutor ? $row['request']->getTutor()->getId().'|'.$row['request']->getSlot()->getId() : $row['request']->getId());
            $perSlot[$key] = max($perSlot[$key] ?? 0, $row['minutes']);
            $sessions[$week] = ($sessions[$week] ?? 0) + 1;
        }
        $minutes = [];
        foreach ($perSlot as $key => $value) {
            $week = explode('|', $key)[0];
            $minutes[$week] = ($minutes[$week] ?? 0) + $value;
        }

        // Past sessions only: the chart stops at the current week.
        $now = $this->clock->now();
        $to = $filter?->to();
        if (null === $to || $to > $now) {
            $to = $now;
        }
        $weeks = [];
        foreach (TutoringStats::weekRange($filter?->from(), $to, array_keys($minutes), $now, $tz) as $monday) {
            $day = $monday->format('Y-m-d');
            $weeks[] = ['week' => $monday, 'minutes' => $minutes[$day] ?? 0, 'sessions' => $sessions[$day] ?? 0];
        }

        return $weeks;
    }

    /**
     * What an admin should look at: reports still missing after the reminder
     * delay (per tutor) and tutees who missed several sessions.
     *
     * @param list<Row> $rows
     *
     * @return array{lateReports: list<array{user: User, count: int, oldest: \DateTimeImmutable}>, absences: list<array{user: User, count: int}>}
     */
    public function alerts(array $rows): array
    {
        $limit = $this->clock->now()->modify(sprintf('-%d days', ReportService::REMINDER_AFTER_DAYS));
        $late = [];
        $absences = [];
        foreach ($rows as $row) {
            $request = $row['request'];
            if ('missing' === $row['state'] && $request->getSlot()->getEndAt() <= $limit) {
                $id = $request->getTutor()->getId();
                $late[$id] ??= ['user' => $request->getTutor(), 'count' => 0, 'oldest' => $request->getSlot()->getStartAt()];
                ++$late[$id]['count'];
                $late[$id]['oldest'] = min($late[$id]['oldest'], $request->getSlot()->getStartAt());
            }
            if ('absent' === $row['state']) {
                $id = $request->getTutee()->getId();
                $absences[$id] ??= ['user' => $request->getTutee(), 'count' => 0];
                ++$absences[$id]['count'];
            }
        }
        $late = array_values($late);
        usort($late, static fn (array $a, array $b): int => [$b['count'], $a['oldest']] <=> [$a['count'], $b['oldest']]);
        $absences = array_values(array_filter($absences, static fn (array $a): bool => $a['count'] >= 2));
        usort($absences, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return ['lateReports' => $late, 'absences' => $absences];
    }

    /** @param list<Row> $rows */
    private static function tutorMinutes(array $rows): int
    {
        $perSlot = [];
        foreach ($rows as $row) {
            $key = $row['request']->getTutor()->getId().'|'.$row['request']->getSlot()->getId();
            $perSlot[$key] = max($perSlot[$key] ?? 0, $row['minutes']);
        }

        return array_sum($perSlot);
    }

    private static function emptyLine(User $user): array
    {
        return [
            'user' => $user,
            'sessions' => 0,
            'tutees' => 0,
            'minutes' => 0,
            'missing' => 0,
            'absent' => 0,
            'fillRate' => null,
            'last' => null,
            'subjects' => array_map(static fn ($s): string => $s->getName(), $user->getTutorSubjects()->toArray()),
        ];
    }
}
