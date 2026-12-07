<?php

namespace App\Report;

use App\Entity\SessionReport;
use App\Entity\TutoringRequest;
use App\Entity\User;
use App\Repository\SessionReportRepository;
use App\Repository\TutoringRequestRepository;
use App\Repository\UserRepository;
use App\Stats\TutoringStats;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Follow-up of the tutoring: who gave how many hours, to whom, which notions,
 * which reports are missing. Figures are computed by PostgreSQL from the view
 * v_held_session (one row per session that took place), never in PHP memory.
 *
 * Counting rules (in the view):
 * - a session = one tutee on one slot (an accepted or done request), once the slot is over;
 * - its time = the length written in the report, 0 if the tutee was absent,
 *   the slot length while the report is missing;
 * - tutor time: a slot with several tutees counts once (the longest report).
 *
 * @phpstan-type Row array{request: TutoringRequest, report: ?SessionReport, minutes: int, state: string}
 */
final class FollowUp
{
    public function __construct(
        private readonly Connection $db,
        private readonly TutoringRequestRepository $requests,
        private readonly SessionReportRepository $reports,
        private readonly UserRepository $users,
        private readonly ClockInterface $clock,
        private readonly string $appTimezone,
    ) {
    }

    /**
     * Past sessions with their report, newest first, as entities (for lists).
     *
     * @return list<Row>
     */
    public function sessions(SessionCriteria $criteria): array
    {
        return $this->rows($this->requests->findPastSessions($this->clock->now(), $criteria));
    }

    /**
     * One page of the past sessions, newest first. state: filled, absent, missing or null for all.
     *
     * @return array{rows: list<Row>, total: int, page: int, pages: int}
     */
    public function page(SessionCriteria $criteria, ?string $state, int $page, int $perPage = 50): array
    {
        [$base, $params, $types] = $this->base($criteria);
        $stateSql = '';
        if (null !== $state) {
            $stateSql = ' WHERE state = :state';
            $params['state'] = $state;
        }
        $total = (int) $this->db->fetchOne($base.' SELECT COUNT(*) FROM base'.$stateSql, $params, $types);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $ids = $this->db->fetchFirstColumn(
            $base.' SELECT request_id FROM base'.$stateSql.' ORDER BY start_at DESC, request_id DESC LIMIT '.$perPage.' OFFSET '.(($page - 1) * $perPage),
            $params,
            $types,
        );

        $byId = [];
        foreach ($this->requests->findWithDetails(array_map('intval', $ids)) as $request) {
            $byId[$request->getId()] = $request;
        }
        $ordered = array_values(array_filter(array_map(static fn ($id) => $byId[(int) $id] ?? null, $ids)));

        return ['rows' => $this->rows($ordered), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * @return array{sessions: int, tutorMinutes: int, tuteeMinutes: int, tutors: int, tutees: int, filled: int, absent: int, missing: int, fillRate: ?int}
     */
    public function summary(SessionCriteria $criteria): array
    {
        [$base, $params, $types] = $this->base($criteria);
        $row = $this->db->fetchAssociative(
            $base.'
            SELECT COUNT(*) AS sessions,
                   COALESCE(SUM(minutes), 0) AS tutee_minutes,
                   COUNT(DISTINCT tutor_id) AS tutors,
                   COUNT(DISTINCT tutee_id) AS tutees,
                   COUNT(*) FILTER (WHERE state = \'filled\') AS filled,
                   COUNT(*) FILTER (WHERE state = \'absent\') AS absent,
                   COUNT(*) FILTER (WHERE state = \'missing\') AS missing,
                   (SELECT COALESCE(SUM(m), 0) FROM (SELECT MAX(minutes) AS m FROM base GROUP BY tutor_id, slot_id) AS per_slot) AS tutor_minutes
            FROM base',
            $params,
            $types,
        ) ?: [];

        $sessions = (int) ($row['sessions'] ?? 0);
        $missing = (int) ($row['missing'] ?? 0);

        return [
            'sessions' => $sessions,
            'tutorMinutes' => (int) ($row['tutor_minutes'] ?? 0),
            'tuteeMinutes' => (int) ($row['tutee_minutes'] ?? 0),
            'tutors' => (int) ($row['tutors'] ?? 0),
            'tutees' => (int) ($row['tutees'] ?? 0),
            'filled' => (int) ($row['filled'] ?? 0),
            'absent' => (int) ($row['absent'] ?? 0),
            'missing' => $missing,
            'fillRate' => $sessions > 0 ? (int) round(100 * ($sessions - $missing) / $sessions) : null,
        ];
    }

    /**
     * One line per tutor: everyone who teaches a subject of these classes today
     * (or this subject), plus anyone who gave a session. Most hours first.
     *
     * @return list<array{user: User, sessions: int, tutees: int, minutes: int, missing: int, absent: int, fillRate: ?int, last: ?\DateTimeImmutable, subjects: list<string>}>
     */
    public function byTutor(SessionCriteria $criteria): array
    {
        [$base, $params, $types] = $this->base($criteria);
        $stats = [];
        foreach ($this->db->fetchAllAssociative(
            $base.',
            per_slot AS (SELECT tutor_id, slot_id, MAX(minutes) AS m FROM base GROUP BY tutor_id, slot_id)
            SELECT b.tutor_id, COUNT(*) AS sessions, COUNT(DISTINCT b.tutee_id) AS tutees,
                   (SELECT COALESCE(SUM(p.m), 0) FROM per_slot p WHERE p.tutor_id = b.tutor_id) AS minutes,
                   COUNT(*) FILTER (WHERE b.state = \'missing\') AS missing,
                   COUNT(*) FILTER (WHERE b.state = \'absent\') AS absent,
                   MAX(b.start_at) AS last
            FROM base b
            GROUP BY b.tutor_id',
            $params,
            $types,
        ) as $row) {
            $stats[(int) $row['tutor_id']] = $row;
        }

        // Tutors of the classes (or of the subject) without any session are listed too.
        [$where, $subjectParams, $subjectTypes] = $this->subjectScope($criteria);
        $subjects = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT uts.user_id, sub.name
             FROM user_tutor_subject uts
             JOIN subject sub ON sub.id = uts.subject_id
             JOIN app_user u ON u.id = uts.user_id
             WHERE sub.is_active AND u.is_active'.$where.'
             ORDER BY sub.name',
            $subjectParams,
            $subjectTypes,
        ) as $row) {
            $subjects[(int) $row['user_id']][] = (string) $row['name'];
        }

        $lines = [];
        foreach ($this->usersById(array_merge(array_keys($stats), array_keys($subjects))) as $id => $user) {
            $s = $stats[$id] ?? null;
            $sessions = (int) ($s['sessions'] ?? 0);
            $missing = (int) ($s['missing'] ?? 0);
            $lines[] = [
                'user' => $user,
                'sessions' => $sessions,
                'tutees' => (int) ($s['tutees'] ?? 0),
                'minutes' => (int) ($s['minutes'] ?? 0),
                'missing' => $missing,
                'absent' => (int) ($s['absent'] ?? 0),
                'fillRate' => $sessions > 0 ? (int) round(100 * ($sessions - $missing) / $sessions) : null,
                'last' => null !== $s ? $this->date($s['last']) : null,
                'subjects' => $subjects[$id] ?? [],
            ];
        }
        usort($lines, static fn (array $a, array $b): int => [$b['minutes'], $b['sessions'], $a['user']->getLastName()] <=> [$a['minutes'], $a['sessions'], $b['user']->getLastName()]);

        return $lines;
    }

    /**
     * One line per tutee who had at least one session, with the time per subject.
     *
     * @return list<array{user: User, sessions: int, minutes: int, absent: int, last: \DateTimeImmutable, subjects: array<string, int>}>
     */
    public function byTutee(SessionCriteria $criteria): array
    {
        [$base, $params, $types] = $this->base($criteria);
        $rows = $this->db->fetchAllAssociative(
            $base.'
            SELECT tutee_id, COUNT(*) AS sessions, COALESCE(SUM(minutes), 0) AS minutes,
                   COUNT(*) FILTER (WHERE state = \'absent\') AS absent, MAX(start_at) AS last
            FROM base GROUP BY tutee_id',
            $params,
            $types,
        );
        $perSubject = [];
        foreach ($this->db->fetchAllAssociative(
            $base.'
            SELECT b.tutee_id, sub.name, SUM(b.minutes) AS minutes
            FROM base b JOIN subject sub ON sub.id = b.subject_id
            GROUP BY b.tutee_id, sub.name
            ORDER BY minutes DESC, sub.name',
            $params,
            $types,
        ) as $row) {
            $perSubject[(int) $row['tutee_id']][(string) $row['name']] = (int) $row['minutes'];
        }

        $users = $this->usersById(array_map(static fn (array $r): int => (int) $r['tutee_id'], $rows));
        $lines = [];
        foreach ($rows as $row) {
            $id = (int) $row['tutee_id'];
            if (!isset($users[$id])) {
                continue;
            }
            $lines[] = [
                'user' => $users[$id],
                'sessions' => (int) $row['sessions'],
                'minutes' => (int) $row['minutes'],
                'absent' => (int) $row['absent'],
                'last' => $this->date($row['last']),
                'subjects' => $perSubject[$id] ?? [],
            ];
        }
        usort($lines, static fn (array $a, array $b): int => [$b['minutes'], $a['user']->getLastName()] <=> [$a['minutes'], $b['user']->getLastName()]);

        return $lines;
    }

    /**
     * Minutes per subject, most first. For a tutor, a slot counts once per subject.
     *
     * @return array<string, int> subject name => minutes
     */
    public function minutesBySubject(SessionCriteria $criteria, bool $asTutor): array
    {
        [$base, $params, $types] = $this->base($criteria);
        $sql = $asTutor
            ? $base.', per_slot AS (SELECT subject_id, tutor_id, slot_id, MAX(minutes) AS m FROM base GROUP BY subject_id, tutor_id, slot_id)
               SELECT sub.name, SUM(p.m) AS minutes FROM per_slot p JOIN subject sub ON sub.id = p.subject_id GROUP BY sub.name ORDER BY minutes DESC, sub.name'
            : $base.' SELECT sub.name, SUM(b.minutes) AS minutes FROM base b JOIN subject sub ON sub.id = b.subject_id GROUP BY sub.name ORDER BY minutes DESC, sub.name';

        return array_map('intval', $this->db->fetchAllKeyValue($sql, $params, $types));
    }

    /**
     * The notions per subject: asked when booking, and seen in the reports.
     * Most seen first, then most asked (asked but never seen: still to cover).
     * With several classes, the subject name says which class ("Langage C · FISA3A").
     *
     * @return list<array{subject: string, reports: int, notions: list<array{name: string, count: int, asked: int, tutees: int}>}>
     */
    public function notions(SessionCriteria $criteria, bool $withClass = false): array
    {
        [$base, $params, $types] = $this->base($criteria);
        $label = $withClass ? "sub.name || ' · ' || c.name" : 'sub.name';
        $reports = $this->db->fetchAllKeyValue(
            $base.' SELECT b.subject_id, COUNT(*) FROM base b WHERE b.state = \'filled\' GROUP BY b.subject_id',
            $params,
            $types,
        );

        $subjects = [];
        foreach ($this->db->fetchAllAssociative(
            $base.',
            seen AS (
                SELECT b.subject_id, srn.notion_id, b.tutee_id FROM base b
                JOIN session_report_notion srn ON srn.session_report_id = b.report_id
                WHERE b.state = \'filled\'
            ),
            asked AS (
                SELECT b.subject_id, trn.notion_id, b.tutee_id FROM base b
                JOIN tutoring_request_notion trn ON trn.tutoring_request_id = b.request_id
            ),
            together AS (
                SELECT subject_id, notion_id, tutee_id, 1 AS s, 0 AS a FROM seen
                UNION ALL
                SELECT subject_id, notion_id, tutee_id, 0, 1 FROM asked
            )
            SELECT t.subject_id, '.$label.' AS subject, n.name AS notion,
                   SUM(t.s) AS seen, SUM(t.a) AS asked, COUNT(DISTINCT t.tutee_id) AS tutees
            FROM together t
            JOIN subject sub ON sub.id = t.subject_id
            JOIN school_class c ON c.id = sub.school_class_id
            JOIN notion n ON n.id = t.notion_id
            GROUP BY t.subject_id, sub.name, c.name, n.name
            ORDER BY seen DESC, asked DESC, n.name',
            $params,
            $types,
        ) as $row) {
            $id = (int) $row['subject_id'];
            $subjects[$id] ??= ['subject' => (string) $row['subject'], 'reports' => (int) ($reports[$id] ?? 0), 'notions' => []];
            $subjects[$id]['notions'][] = [
                'name' => (string) $row['notion'],
                'count' => (int) $row['seen'],
                'asked' => (int) $row['asked'],
                'tutees' => (int) $row['tutees'],
            ];
        }

        $result = array_values($subjects);
        usort($result, static fn (array $a, array $b): int => [$b['reports'], $a['subject']] <=> [$a['reports'], $b['subject']]);

        return $result;
    }

    /**
     * Tutoring time per week (Monday, school time), empty weeks included, up to
     * the current week. For a tutor, a slot with several tutees counts once.
     *
     * @return list<array{week: \DateTimeImmutable, minutes: int, sessions: int}>
     */
    public function weekly(SessionCriteria $criteria, bool $asTutor): array
    {
        [$base, $params, $types] = $this->base($criteria);
        $params['tz'] = $this->appTimezone;
        $week = "to_char(date_trunc('week', start_at AT TIME ZONE :tz), 'YYYY-MM-DD')";
        $minutesSql = $asTutor
            ? $base.', per_slot AS (SELECT tutor_id, slot_id, MIN(start_at) AS start_at, MAX(minutes) AS m FROM base GROUP BY tutor_id, slot_id)
               SELECT '.$week.' AS week, SUM(m) FROM per_slot GROUP BY 1'
            : $base.' SELECT '.$week.' AS week, SUM(minutes) FROM base GROUP BY 1';
        $minutes = array_map('intval', $this->db->fetchAllKeyValue($minutesSql, $params, $types));
        $sessions = array_map('intval', $this->db->fetchAllKeyValue($base.' SELECT '.$week.' AS week, COUNT(*) FROM base GROUP BY 1', $params, $types));

        $now = $this->clock->now();
        $to = null === $criteria->to || $criteria->to > $now ? $now : $criteria->to;
        $weeks = [];
        foreach (TutoringStats::weekRange($criteria->from, $to, array_keys($minutes), $now, new \DateTimeZone($this->appTimezone)) as $monday) {
            $day = $monday->format('Y-m-d');
            $weeks[] = ['week' => $monday, 'minutes' => $minutes[$day] ?? 0, 'sessions' => $sessions[$day] ?? 0];
        }

        return $weeks;
    }

    /**
     * What an admin should look at: reports still missing after the reminder
     * delay (per tutor) and tutees who missed several sessions.
     *
     * @return array{lateReports: list<array{user: User, count: int, oldest: \DateTimeImmutable}>, absences: list<array{user: User, count: int}>}
     */
    public function alerts(SessionCriteria $criteria): array
    {
        [$base, $params, $types] = $this->base($criteria);
        $params['late'] = $this->utc($this->clock->now()->modify(sprintf('-%d days', ReportService::REMINDER_AFTER_DAYS)));
        $late = $this->db->fetchAllAssociative(
            $base.' SELECT tutor_id, COUNT(*) AS n, MIN(start_at) AS oldest FROM base
                    WHERE state = \'missing\' AND end_at <= CAST(:late AS timestamptz)
                    GROUP BY tutor_id ORDER BY n DESC, oldest',
            $params,
            $types,
        );
        $absences = $this->db->fetchAllAssociative(
            $base.' SELECT tutee_id, COUNT(*) AS n FROM base WHERE state = \'absent\' GROUP BY tutee_id HAVING COUNT(*) >= 2 ORDER BY n DESC',
            $params,
            $types,
        );

        $users = $this->usersById(array_merge(
            array_map(static fn (array $r): int => (int) $r['tutor_id'], $late),
            array_map(static fn (array $r): int => (int) $r['tutee_id'], $absences),
        ));

        return [
            'lateReports' => array_values(array_filter(array_map(fn (array $r): ?array => isset($users[(int) $r['tutor_id']])
                ? ['user' => $users[(int) $r['tutor_id']], 'count' => (int) $r['n'], 'oldest' => $this->date($r['oldest'])]
                : null, $late))),
            'absences' => array_values(array_filter(array_map(static fn (array $r): ?array => isset($users[(int) $r['tutee_id']])
                ? ['user' => $users[(int) $r['tutee_id']], 'count' => (int) $r['n']]
                : null, $absences))),
        ];
    }

    /**
     * "WITH base AS (...)": the past sessions matching the criteria, from the view.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function base(SessionCriteria $c): array
    {
        $where = ['v.end_at <= CAST(:now AS timestamptz)'];
        $params = ['now' => $this->utc($this->clock->now())];
        $types = [];
        if (null !== $c->classIds) {
            // No class in scope: nothing to show (never "every class").
            $where[] = [] === $c->classIds ? 'FALSE' : 'v.school_class_id IN (:classes)';
            $params['classes'] = $c->classIds;
            $types['classes'] = ArrayParameterType::INTEGER;
        }
        if (null !== $c->from) {
            $where[] = 'v.start_at >= CAST(:from AS timestamptz)';
            $params['from'] = $this->utc($c->from);
        }
        if (null !== $c->to) {
            $where[] = 'v.start_at < CAST(:to AS timestamptz)';
            $params['to'] = $this->utc($c->to);
        }
        foreach (['subject_id' => $c->subjectId, 'tutor_id' => $c->tutorId, 'tutee_id' => $c->tuteeId] as $column => $value) {
            if (null !== $value) {
                $where[] = "v.$column = :$column";
                $params[$column] = $value;
            }
        }

        return ['WITH base AS (SELECT v.* FROM v_held_session v WHERE '.implode(' AND ', $where).')', $params, $types];
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>} condition on "sub" (subject) for the scope */
    private function subjectScope(SessionCriteria $c): array
    {
        if (null !== $c->subjectId) {
            return [' AND sub.id = :subject', ['subject' => $c->subjectId], []];
        }
        if (null === $c->classIds) {
            return ['', [], []];
        }
        if ([] === $c->classIds) {
            return [' AND FALSE', [], []];
        }

        return [' AND sub.school_class_id IN (:classes)', ['classes' => $c->classIds], ['classes' => ArrayParameterType::INTEGER]];
    }

    /**
     * @param list<TutoringRequest> $requests
     *
     * @return list<Row>
     */
    private function rows(array $requests): array
    {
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

    /**
     * @param list<int> $ids
     *
     * @return array<int, User> in the order of the ids, without duplicates
     */
    private function usersById(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ([] === $ids) {
            return [];
        }
        $found = [];
        foreach ($this->users->findBy(['id' => $ids]) as $user) {
            $found[$user->getId()] = $user;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $ordered[$id] = $found[$id];
            }
        }

        return $ordered;
    }

    private function date(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value);
    }

    private function utc(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
    }
}
