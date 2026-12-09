<?php

namespace App\Export;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Stats\Period;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Tutoring certificate of a tutor: only sessions whose report was filled count
 * (an absence or a missing report proves nothing), a slot with several tutees
 * counts once in the hours. The certificate carries a signed code: anyone can
 * check on the site that a PDF was not edited.
 */
final class AttestationService
{
    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly ClockInterface $clock,
        private readonly string $appTimezone,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {
    }

    /**
     * @return array{
     *     tutor: User, period: Period, from: \DateTimeImmutable, to: \DateTimeImmutable, generatedAt: \DateTimeImmutable,
     *     minutes: int, sessions: int, tutees: int, slots: int,
     *     subjects: list<array{name: string, sessions: int, minutes: int}>,
     *     notions: list<array{name: string, count: int}>,
     *     list: list<array{start: \DateTimeImmutable, end: \DateTimeImmutable, subjects: string, tutees: int, minutes: int}>,
     *     code: string
     * }
     */
    public function build(User $tutor, Period $period): array
    {
        [$base, $params] = $this->base($tutor, $period);
        $totals = $this->db->fetchAssociative(
            $base.' SELECT COUNT(*) AS sessions, COUNT(DISTINCT tutee_id) AS tutees, COUNT(DISTINCT slot_id) AS slots,
                    MIN(start_at) AS first, MAX(start_at) AS last,
                    (SELECT COALESCE(SUM(m), 0) FROM (SELECT MAX(minutes) AS m FROM base GROUP BY slot_id) AS per_slot) AS minutes
             FROM base',
            $params,
        ) ?: [];

        $subjects = array_map(static fn (array $r): array => ['name' => (string) $r['name'], 'sessions' => (int) $r['sessions'], 'minutes' => (int) $r['minutes']], $this->db->fetchAllAssociative(
            $base.', per_slot AS (SELECT subject_id, slot_id, COUNT(*) AS n, MAX(minutes) AS m FROM base GROUP BY subject_id, slot_id)
             SELECT sub.name, SUM(p.n) AS sessions, SUM(p.m) AS minutes FROM per_slot p JOIN subject sub ON sub.id = p.subject_id
             GROUP BY sub.name ORDER BY minutes DESC, sub.name',
            $params,
        ));
        $notions = array_map(static fn (array $r): array => ['name' => (string) $r['name'], 'count' => (int) $r['n']], $this->db->fetchAllAssociative(
            $base.' SELECT n.name, COUNT(*) AS n FROM base b
             JOIN session_report_notion srn ON srn.session_report_id = b.report_id JOIN notion n ON n.id = srn.notion_id
             GROUP BY n.name ORDER BY n DESC, n.name LIMIT 8',
            $params,
        ));
        $list = array_map(static fn (array $r): array => [
            'start' => new \DateTimeImmutable($r['start_at']),
            'end' => new \DateTimeImmutable($r['end_at']),
            'subjects' => (string) $r['subjects'],
            'tutees' => (int) $r['tutees'],
            'minutes' => (int) $r['minutes'],
        ], $this->db->fetchAllAssociative(
            $base.' SELECT MIN(b.start_at) AS start_at, MIN(b.end_at) AS end_at, string_agg(DISTINCT sub.name, \', \') AS subjects,
                    COUNT(*) AS tutees, MAX(b.minutes) AS minutes
             FROM base b JOIN subject sub ON sub.id = b.subject_id
             GROUP BY b.slot_id ORDER BY start_at',
            $params,
        ));

        $now = $this->clock->now();
        $tz = new \DateTimeZone($this->appTimezone);
        // Dates shown: the period, without going past today; "everything" starts at the first session.
        $from = $period->from ?? (isset($totals['first']) ? new \DateTimeImmutable($totals['first']) : $now);
        $to = null !== $period->to && $period->to < $now ? $period->to->modify('-1 second') : $now;
        $minutes = (int) ($totals['minutes'] ?? 0);
        $sessions = (int) ($totals['sessions'] ?? 0);

        return [
            'tutor' => $tutor,
            'period' => $period,
            'from' => $from->setTimezone($tz),
            'to' => $to->setTimezone($tz),
            'generatedAt' => $now->setTimezone($tz),
            'minutes' => $minutes,
            'sessions' => $sessions,
            'tutees' => (int) ($totals['tutees'] ?? 0),
            'slots' => (int) ($totals['slots'] ?? 0),
            'subjects' => $subjects,
            'notions' => $notions,
            'list' => $list,
            'code' => $this->sign([(int) $tutor->getId(), $from->setTimezone($tz)->format('Ymd'), $to->setTimezone($tz)->format('Ymd'), $minutes, $sessions, $now->setTimezone($tz)->format('Ymd')]),
        ];
    }

    /**
     * What a verification code says, when its signature is right.
     *
     * @return ?array{tutor: ?User, from: \DateTimeImmutable, to: \DateTimeImmutable, minutes: int, sessions: int, generatedAt: \DateTimeImmutable}
     */
    public function verify(string $code): ?array
    {
        $parts = explode('.', $code);
        if (7 !== count($parts)) {
            return null;
        }
        $signature = array_pop($parts);
        if (!hash_equals($this->signature(implode('.', $parts)), $signature)) {
            return null;
        }
        [$tutorId, $from, $to, $minutes, $sessions, $generated] = $parts;
        $tz = new \DateTimeZone($this->appTimezone);
        $date = static fn (string $ymd): \DateTimeImmutable => \DateTimeImmutable::createFromFormat('!Ymd', $ymd, $tz) ?: new \DateTimeImmutable('@0');

        return [
            'tutor' => $this->users->find((int) $tutorId),
            'from' => $date($from),
            'to' => $date($to),
            'minutes' => (int) $minutes,
            'sessions' => (int) $sessions,
            'generatedAt' => $date($generated),
        ];
    }

    /** @param list<int|string> $values */
    private function sign(array $values): string
    {
        $data = implode('.', $values);

        return $data.'.'.$this->signature($data);
    }

    private function signature(string $data): string
    {
        return substr(rtrim(strtr(base64_encode(hash_hmac('sha256', 'attestation|'.$data, $this->secret, true)), '+/', '-_'), '='), 0, 22);
    }

    /** @return array{0: string, 1: array<string, mixed>} "WITH base AS (...)": the tutor's sessions with a filled report */
    private function base(User $tutor, Period $period): array
    {
        $where = ['v.tutor_id = :tutor', "v.state = 'filled'", 'v.end_at <= CAST(:now AS timestamptz)'];
        $params = ['tutor' => $tutor->getId(), 'now' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP')];
        if (null !== $period->from) {
            $where[] = 'v.start_at >= CAST(:from AS timestamptz)';
            $params['from'] = $period->from->format('Y-m-d H:i:sP');
        }
        if (null !== $period->to) {
            $where[] = 'v.start_at < CAST(:to AS timestamptz)';
            $params['to'] = $period->to->format('Y-m-d H:i:sP');
        }

        return ['WITH base AS (SELECT v.* FROM v_held_session v WHERE '.implode(' AND ', $where).')', $params];
    }
}
