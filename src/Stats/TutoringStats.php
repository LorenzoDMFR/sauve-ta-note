<?php

namespace App\Stats;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Figures for the admin statistics page, computed in plain SQL (PostgreSQL),
 * limited to the classes of the filter.
 *
 * Privacy: only totals per subject and per tutor. The page never lists who was
 * helped, because needing help says something about a student's results.
 * A "session" is a request that was accepted (planned) or done.
 */
final class TutoringStats
{
    public const MAX_WEEKS = 26;

    private const SESSION = "r.status IN ('accepted', 'done')";

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly string $appTimezone,
    ) {
    }

    /** @return array{requests: int, sessions: int, upcoming: int, tutees: int, tutors: int, hours: float, pending: int, unmet: int, acceptanceRate: ?int} */
    public function summary(?Filter $filter = null): array
    {
        [$where, $params] = $this->where($filter);
        $params['now'] = $this->utc($this->clock->now());

        $row = $this->db->fetchAssociative(
            'SELECT
                COUNT(*) AS requests,
                COUNT(*) FILTER (WHERE '.self::SESSION.') AS sessions,
                COUNT(*) FILTER (WHERE r.status = \'accepted\' AND s.start_at > CAST(:now AS timestamptz)) AS upcoming,
                COUNT(DISTINCT r.tutee_id) FILTER (WHERE '.self::SESSION.') AS tutees,
                COUNT(DISTINCT r.tutor_id) FILTER (WHERE '.self::SESSION.') AS tutors,
                COUNT(*) FILTER (WHERE r.status = \'pending\') AS pending,
                COUNT(*) FILTER (WHERE r.status IN (\'declined\', \'expired\')) AS unmet
             FROM tutoring_request r
             JOIN tutoring_slot s ON s.id = r.slot_id
             WHERE TRUE '.$where,
            $params,
        ) ?: [];

        $sessions = (int) ($row['sessions'] ?? 0);
        $answered = $sessions + (int) ($row['unmet'] ?? 0);

        return [
            'requests' => (int) ($row['requests'] ?? 0),
            'sessions' => $sessions,
            'upcoming' => (int) ($row['upcoming'] ?? 0),
            'tutees' => (int) ($row['tutees'] ?? 0),
            'tutors' => (int) ($row['tutors'] ?? 0),
            'hours' => $this->tutoringHours($filter),
            'pending' => (int) ($row['pending'] ?? 0),
            'unmet' => (int) ($row['unmet'] ?? 0),
            // Accepted among the requests that got an answer (cancellations are left out).
            'acceptanceRate' => $answered > 0 ? (int) round(100 * $sessions / $answered) : null,
        ];
    }

    /**
     * One row per active subject, most helped first.
     *
     * @return list<array{id: int, subject: string, tutees: int, sessions: int, requests: int, pending: int, unmet: int, tutors: int}>
     */
    public function bySubject(?Filter $filter = null): array
    {
        [$where, $params] = $this->where($filter);
        $counts = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT r.subject_id AS id,
                COUNT(DISTINCT r.tutee_id) FILTER (WHERE '.self::SESSION.') AS tutees,
                COUNT(*) FILTER (WHERE '.self::SESSION.') AS sessions,
                COUNT(*) AS requests,
                COUNT(*) FILTER (WHERE r.status = \'pending\') AS pending,
                COUNT(*) FILTER (WHERE r.status IN (\'declined\', \'expired\')) AS unmet
             FROM tutoring_request r
             JOIN tutoring_slot s ON s.id = r.slot_id
             WHERE TRUE '.$where.'
             GROUP BY r.subject_id',
            $params,
        ) as $row) {
            $counts[(int) $row['id']] = $row;
        }

        // Tutors available today in each subject (supply, to compare with the demand).
        $tutors = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT uts.subject_id AS id, COUNT(*) AS tutors
             FROM user_tutor_subject uts
             JOIN app_user u ON u.id = uts.user_id
             WHERE u.is_active AND NOT u.is_paused
             GROUP BY uts.subject_id',
        ) as $row) {
            $tutors[(int) $row['id']] = (int) $row['tutors'];
        }

        $rows = [];
        $multi = null !== $filter && $filter->isMultiClass();
        foreach ($this->db->fetchAllAssociative(
            'SELECT sub.id, sub.name, c.name AS class FROM subject sub JOIN school_class c ON c.id = sub.school_class_id
             WHERE (sub.is_active OR sub.id IN (SELECT subject_id FROM tutoring_request))'.self::classSql($filter, 'sub.school_class_id').'
             ORDER BY sub.name, c.name',
        ) as $subject) {
            $id = (int) $subject['id'];
            if (null !== $filter?->subject && $filter->subject->getId() !== $id) {
                continue;
            }
            $c = $counts[$id] ?? [];
            $rows[] = [
                'id' => $id,
                'subject' => $multi ? $subject['name'].' · '.$subject['class'] : (string) $subject['name'],
                'tutees' => (int) ($c['tutees'] ?? 0),
                'sessions' => (int) ($c['sessions'] ?? 0),
                'requests' => (int) ($c['requests'] ?? 0),
                'pending' => (int) ($c['pending'] ?? 0),
                'unmet' => (int) ($c['unmet'] ?? 0),
                'tutors' => $tutors[$id] ?? 0,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$b['tutees'], $b['sessions'], $a['subject']] <=> [$a['tutees'], $a['sessions'], $b['subject']]);

        return $rows;
    }

    /**
     * Sessions per week (Monday, school time), with empty weeks filled in.
     * At most the last MAX_WEEKS weeks of the period.
     *
     * @return list<array{week: \DateTimeImmutable, sessions: int}>
     */
    public function weekly(?Filter $filter = null): array
    {
        [$where, $params] = $this->where($filter);
        $params['tz'] = $this->appTimezone;

        $byWeek = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT to_char(date_trunc(\'week\', s.start_at AT TIME ZONE :tz), \'YYYY-MM-DD\') AS week, COUNT(*) AS sessions
             FROM tutoring_request r
             JOIN tutoring_slot s ON s.id = r.slot_id
             WHERE '.self::SESSION.' '.$where.'
             GROUP BY 1
             ORDER BY 1',
            $params,
        ) as $row) {
            $byWeek[$row['week']] = (int) $row['sessions'];
        }

        $weeks = [];
        foreach (self::weekRange($filter?->from(), $filter?->to(), array_keys($byWeek), $this->clock->now(), new \DateTimeZone($this->appTimezone)) as $monday) {
            $weeks[] = ['week' => $monday, 'sessions' => $byWeek[$monday->format('Y-m-d')] ?? 0];
        }

        return $weeks;
    }

    /**
     * Mondays to show on a weekly chart: from the start of the period (or the
     * first data) to its end (or the current week, or the last planned week).
     *
     * @param list<string> $dataWeeks Mondays with data, Y-m-d
     *
     * @return list<\DateTimeImmutable>
     */
    public static function weekRange(?\DateTimeImmutable $from, ?\DateTimeImmutable $to, array $dataWeeks, \DateTimeImmutable $now, \DateTimeZone $tz): array
    {
        $monday = static fn (\DateTimeImmutable $d): \DateTimeImmutable => $d->setTimezone($tz)->modify('monday this week')->setTime(0, 0);
        sort($dataWeeks);
        $current = $monday($now);
        $lastData = [] !== $dataWeeks ? new \DateTimeImmutable(end($dataWeeks), $tz) : null;
        $last = null !== $to ? $monday($to->modify('-1 second')) : max($current, $lastData ?? $current);
        $first = null !== $from ? $monday($from) : ([] !== $dataWeeks ? new \DateTimeImmutable($dataWeeks[0], $tz) : $current);
        $earliest = $last->modify(sprintf('-%d weeks', self::MAX_WEEKS - 1));
        if ($first < $earliest) {
            $first = $earliest;
        }

        $weeks = [];
        for ($w = $first; $w <= $last; $w = $w->modify('+1 week')) {
            $weeks[] = $w;
        }

        return $weeks;
    }

    /**
     * Tutors who gave the most time. Hours count each slot once per tutor,
     * even when several students were helped together.
     *
     * @return list<array{id: int, name: string, slots: int, sessions: int, hours: float}>
     */
    public function topTutors(?Filter $filter = null, int $limit = 10): array
    {
        [$where, $params] = $this->where($filter);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => trim($row['first_name'].' '.$row['last_name']),
            'slots' => (int) $row['slots'],
            'sessions' => (int) $row['sessions'],
            'hours' => round((float) $row['hours'], 1),
        ], $this->db->fetchAllAssociative(
            'WITH given AS (
                SELECT r.tutor_id, r.slot_id, COUNT(*) AS tutees
                FROM tutoring_request r
                JOIN tutoring_slot s ON s.id = r.slot_id
                WHERE '.self::SESSION.' '.$where.'
                GROUP BY r.tutor_id, r.slot_id
             )
             SELECT u.id, u.first_name, u.last_name, COUNT(*) AS slots, SUM(g.tutees) AS sessions,
                    SUM(EXTRACT(EPOCH FROM (s.end_at - s.start_at))) / 3600 AS hours
             FROM given g
             JOIN app_user u ON u.id = g.tutor_id
             JOIN tutoring_slot s ON s.id = g.slot_id
             GROUP BY u.id, u.first_name, u.last_name
             ORDER BY hours DESC, sessions DESC, u.last_name
             LIMIT '.max(1, $limit),
            $params,
        ));
    }

    /**
     * The notions students ask for when booking, per subject, and how often
     * they were then covered in a report: what the class struggles with.
     *
     * @return list<array{subject: string, requests: int, notions: list<array{name: string, asked: int, seen: int}>}>
     */
    public function requestedNotions(?Filter $filter = null): array
    {
        [$where, $params] = $this->where($filter);
        $label = null !== $filter && $filter->isMultiClass() ? "sub.name || ' · ' || c.name" : 'sub.name';
        $subjects = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT sub.id AS subject_id, '.$label.' AS subject, n.name AS notion, COUNT(*) AS asked,
                    COUNT(rep.id) FILTER (WHERE EXISTS (
                        SELECT 1 FROM session_report_notion srn WHERE srn.session_report_id = rep.id AND srn.notion_id = n.id
                    )) AS seen
             FROM tutoring_request_notion trn
             JOIN tutoring_request r ON r.id = trn.tutoring_request_id
             JOIN tutoring_slot s ON s.id = r.slot_id
             JOIN notion n ON n.id = trn.notion_id
             JOIN subject sub ON sub.id = n.subject_id
             JOIN school_class c ON c.id = sub.school_class_id
             LEFT JOIN session_report rep ON rep.request_id = r.id AND NOT rep.tutee_absent
             WHERE TRUE '.$where.'
             GROUP BY sub.id, sub.name, c.name, n.name
             ORDER BY asked DESC, n.name',
            $params,
        ) as $row) {
            $id = (int) $row['subject_id'];
            $subjects[$id] ??= ['subject' => (string) $row['subject'], 'requests' => 0, 'notions' => []];
            $subjects[$id]['notions'][] = ['name' => (string) $row['notion'], 'asked' => (int) $row['asked'], 'seen' => (int) $row['seen']];
        }

        // Requests with at least one notion, per subject.
        foreach ($this->db->fetchAllKeyValue(
            'SELECT r.subject_id, COUNT(DISTINCT r.id)
             FROM tutoring_request r
             JOIN tutoring_slot s ON s.id = r.slot_id
             WHERE EXISTS (SELECT 1 FROM tutoring_request_notion trn WHERE trn.tutoring_request_id = r.id) '.$where.'
             GROUP BY r.subject_id',
            $params,
        ) as $id => $count) {
            if (isset($subjects[(int) $id])) {
                $subjects[(int) $id]['requests'] = (int) $count;
            }
        }

        $result = array_values($subjects);
        usort($result, static fn (array $a, array $b): int => [$b['requests'], $a['subject']] <=> [$a['requests'], $b['subject']]);

        return $result;
    }

    /** @return list<string> active subjects of the classes shown where nobody can help right now ("FHS · FISA3A" with several classes) */
    public function subjectsWithoutTutor(?Filter $filter = null): array
    {
        $label = null !== $filter && $filter->isMultiClass() ? "sub.name || ' · ' || c.name" : 'sub.name';

        return $this->db->fetchFirstColumn(
            'SELECT '.$label.' FROM subject sub JOIN school_class c ON c.id = sub.school_class_id
             WHERE sub.is_active AND NOT c.is_archived'.self::classSql($filter, 'sub.school_class_id').' AND NOT EXISTS (
                SELECT 1 FROM user_tutor_subject uts JOIN app_user u ON u.id = uts.user_id
                WHERE uts.subject_id = sub.id AND u.is_active AND NOT u.is_paused
             )
             ORDER BY sub.name, c.name',
        );
    }

    private function tutoringHours(?Filter $filter): float
    {
        [$where, $params] = $this->where($filter);
        $hours = $this->db->fetchOne(
            'SELECT COALESCE(SUM(EXTRACT(EPOCH FROM (s.end_at - s.start_at))), 0) / 3600 FROM (
                SELECT DISTINCT r.tutor_id, r.slot_id FROM tutoring_request r
                JOIN tutoring_slot s ON s.id = r.slot_id
                WHERE '.self::SESSION.' '.$where.'
             ) x JOIN tutoring_slot s ON s.id = x.slot_id',
            $params,
        );

        return round((float) $hours, 1);
    }

    /** @return array{0: string, 1: array<string, string|int>} SQL conditions on the slot date and the subject, and their parameters */
    private function where(?Filter $filter): array
    {
        $where = self::classSql($filter, 's.school_class_id');
        $params = [];
        if (null !== $filter?->from()) {
            $where .= ' AND s.start_at >= CAST(:from AS timestamptz)';
            $params['from'] = $this->utc($filter->from());
        }
        if (null !== $filter?->to()) {
            $where .= ' AND s.start_at < CAST(:to AS timestamptz)';
            $params['to'] = $this->utc($filter->to());
        }
        if (null !== $filter?->subject) {
            $where .= ' AND r.subject_id = :subject';
            $params['subject'] = (int) $filter->subject->getId();
        }

        return [$where, $params];
    }

    /** " AND column IN (1, 2)" for the classes shown (ids are integers, inlined safely); nothing without a filter. */
    private static function classSql(?Filter $filter, string $column): string
    {
        if (null === $filter) {
            return '';
        }
        $ids = $filter->classIds();

        return [] === $ids ? ' AND FALSE' : sprintf(' AND %s IN (%s)', $column, implode(', ', array_map('intval', $ids)));
    }

    private function utc(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
    }
}
