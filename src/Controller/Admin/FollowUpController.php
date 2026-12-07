<?php

namespace App\Controller\Admin;

use App\Entity\TutoringRequest;
use App\Entity\User;
use App\Report\FollowUp;
use App\Repository\SessionReportRepository;
use App\Repository\SubjectRepository;
use App\Repository\TutoringRequestRepository;
use App\Repository\UserRepository;
use App\Stats\ColumnChart;
use App\Stats\FilterFactory;
use App\Stats\Trend;
use App\Stats\TutoringStats;
use App\Twig\AppExtension;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Follow-up of the tutoring: hours per tutor and per tutee, notions asked and
 * covered, every session with its report, what needs attention. Admins only.
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute('/follow-up', name: 'follow_up')]
final class FollowUpController extends AbstractController
{
    public const VIEWS = ['tutors' => 'Tuteurs', 'tutees' => 'Élèves', 'notions' => 'Notions', 'sessions' => 'Séances'];
    public const STATES = ['missing' => 'Fiches manquantes', 'absent' => 'Absences', 'filled' => 'Remplies'];

    public function __construct(
        private readonly FollowUp $followUp,
        private readonly FilterFactory $filters,
        private readonly SubjectRepository $subjects,
    ) {
    }

    #[AdminRoute('/', name: 'index')]
    public function index(Request $request, TutoringStats $stats, TutoringRequestRepository $requests, ClockInterface $clock): Response
    {
        $filter = $this->filters->fromRequest($request);
        $view = $request->query->get('view');
        $view = isset(self::VIEWS[$view]) ? $view : 'tutors';
        $state = $request->query->get('state');
        $state = isset(self::STATES[$state]) ? $state : null;

        $rows = $this->followUp->forFilter($filter);
        $summary = $this->followUp->summary($rows);
        $previous = $filter->previous();
        $before = null !== $previous ? $this->followUp->summary($this->followUp->forFilter($previous)) : null;
        if (0 === ($before['sessions'] ?? 0)) {
            $before = null; // nothing to compare with
        }

        $now = $clock->now();
        $unanswered = array_values(array_filter(
            $requests->findUnansweredSoon($now, $now->modify('+24 hours')),
            static fn (TutoringRequest $r): bool => null === $filter->subject || $r->getSubject() === $filter->subject,
        ));
        $tutors = 'tutors' === $view ? $this->followUp->byTutor($rows, $filter->subject) : [];
        $tutees = 'tutees' === $view ? $this->followUp->byTutee($rows) : [];

        return $this->render('admin/follow_up/index.html.twig', [
            'filter' => $filter,
            'subjects' => $this->subjects->findActive(),
            'view' => $view,
            'views' => self::VIEWS,
            'state' => $state,
            'states' => self::STATES,
            'summary' => $summary,
            'previousLabel' => null !== $before ? $filter->period->previousLabel : null,
            'trends' => [
                'minutes' => Trend::compare($summary['tutorMinutes'], $before['tutorMinutes'] ?? null, 'minutes'),
                'sessions' => Trend::compare($summary['sessions'], $before['sessions'] ?? null),
                'tutees' => Trend::compare($summary['tutees'], $before['tutees'] ?? null),
                'fillRate' => Trend::compare($summary['fillRate'], $before['fillRate'] ?? null, 'percent'),
                'absent' => Trend::compare($summary['absent'], $before['absent'] ?? null, higherIsBetter: false),
            ],
            'alerts' => $this->followUp->alerts($rows) + [
                'unanswered' => $unanswered,
                'withoutTutor' => null === $filter->subject ? $stats->subjectsWithoutTutor() : [],
            ],
            'weekChart' => self::hoursChart($this->followUp->weekly($rows, true, $filter)),
            'tutors' => $tutors,
            'maxTutorMinutes' => max([1, ...array_column($tutors, 'minutes')]),
            'tutees' => $tutees,
            'maxTuteeMinutes' => max([1, ...array_column($tutees, 'minutes')]),
            'notions' => 'notions' === $view ? FollowUp::notions($rows) : [],
            'rows' => 'sessions' === $view ? array_values(array_filter($rows, static fn (array $r): bool => null === $state || $r['state'] === $state)) : [],
            'stateCounts' => array_count_values(array_column($rows, 'state')),
        ]);
    }

    #[AdminRoute('/person/{id}', name: 'person', options: ['requirements' => ['id' => '\d+']])]
    public function person(User $person, Request $request): Response
    {
        $filter = $this->filters->fromRequest($request, withSubject: false);
        $asTutor = $this->followUp->forFilter($filter, tutor: $person);
        $asTutee = $this->followUp->forFilter($filter, tutee: $person);

        return $this->render('admin/follow_up/person.html.twig', [
            'person' => $person,
            'filter' => $filter,
            'tutor' => [
                'rows' => $asTutor,
                'summary' => $this->followUp->summary($asTutor),
                'subjects' => FollowUp::minutesBySubject($asTutor, true),
                'notions' => FollowUp::notions($asTutor),
                'chart' => self::hoursChart($this->followUp->weekly($asTutor, true, $filter)),
                'tutees' => $this->people($asTutor, false),
            ],
            'tutee' => [
                'rows' => $asTutee,
                'summary' => $this->followUp->summary($asTutee),
                'subjects' => FollowUp::minutesBySubject($asTutee, false),
                'notions' => FollowUp::notions($asTutee),
                'chart' => self::hoursChart($this->followUp->weekly($asTutee, false, $filter)),
                'tutors' => $this->people($asTutee, true),
            ],
        ]);
    }

    #[AdminRoute('/session/{id}', name: 'session', options: ['requirements' => ['id' => '\d+']])]
    public function session(TutoringRequest $session, SessionReportRepository $reports): Response
    {
        $report = $reports->findOneByRequest($session);
        $seen = $report ? array_map(static fn ($n): int => (int) $n->getId(), $report->getNotions()->toArray()) : [];

        return $this->render('admin/follow_up/session.html.twig', [
            'session' => $session,
            'report' => $report,
            'seen' => $seen,
            'asked' => array_map(static fn ($n): int => (int) $n->getId(), $session->getNotions()->toArray()),
        ]);
    }

    /**
     * The sessions of the filter, for a spreadsheet (separator ";", UTF-8 with BOM for Excel).
     * Optional: ?person=ID (as tutor or tutee) and ?state=missing|absent|filled.
     */
    #[AdminRoute('/export', name: 'export')]
    public function export(Request $request, string $appTimezone, UserRepository $users): Response
    {
        $person = $request->query->getInt('person') > 0 ? $users->find($request->query->getInt('person')) : null;
        $filter = $this->filters->fromRequest($request, withSubject: null === $person);
        $rows = null === $person
            ? $this->followUp->forFilter($filter)
            : [...$this->followUp->forFilter($filter, tutor: $person), ...$this->followUp->forFilter($filter, tutee: $person)];
        usort($rows, static fn (array $a, array $b): int => $b['request']->getSlot()->getStartAt() <=> $a['request']->getSlot()->getStartAt());
        $state = $request->query->get('state');
        if (isset(self::STATES[$state])) {
            $rows = array_filter($rows, static fn (array $r): bool => $r['state'] === $state);
        }

        $tz = new \DateTimeZone($appTimezone);
        $states = ['filled' => 'Remplie', 'absent' => 'Élève absent', 'missing' => 'Fiche manquante'];
        $names = static fn (iterable $notions): string => implode(', ', array_map(static fn ($n): string => $n->getName(), [...$notions]));

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Date', 'Début', 'Fin', 'Matière', 'Tuteur', 'Élève', 'Fiche', 'Durée (min)', 'Notions demandées', 'Notions vues', 'Avant', 'Après'], ';', '"', '');
        foreach ($rows as $row) {
            $r = $row['request'];
            $report = $row['report'];
            fputcsv($out, array_map(self::cell(...), [
                $r->getSlot()->getStartAt()->setTimezone($tz)->format('d/m/Y'),
                $r->getSlot()->getStartAt()->setTimezone($tz)->format('H:i'),
                $r->getSlot()->getEndAt()->setTimezone($tz)->format('H:i'),
                $r->getSubject()->getName(),
                $r->getTutor()->getFullName(),
                $r->getTutee()->getFullName(),
                $states[$row['state']],
                (string) $row['minutes'],
                $names($r->getNotions()),
                $report ? $names($report->getNotions()) : '',
                $report?->getBefore() ?? '',
                $report?->getAfter() ?? '',
            ]), ';', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        $slug = null !== $person ? '-'.preg_replace('/[^a-z0-9]+/', '-', strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT', $person->getFullName()))) : '';
        $response = new Response($csv);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            sprintf('suivi-tutorat%s-%s.csv', rtrim($slug, '-'), (new \DateTimeImmutable('now', $tz))->format('Y-m-d')),
        ));

        return $response;
    }

    /**
     * Hours per week as a column chart.
     *
     * @param list<array{week: \DateTimeImmutable, minutes: int, sessions: int}> $weeks
     */
    private static function hoursChart(array $weeks): array
    {
        return ColumnChart::build(array_map(static fn (array $w): array => [
            'label' => $w['week']->format('d/m'),
            'value' => round($w['minutes'] / 60, 2),
            'display' => AppExtension::duration($w['minutes']),
            'title' => sprintf('Semaine du %s : %s, %d séance%s', $w['week']->format('d/m/Y'), AppExtension::duration($w['minutes']), $w['sessions'], $w['sessions'] > 1 ? 's' : ''),
        ], $weeks));
    }

    /**
     * The people on the other side (tutees of a tutor, tutors of a tutee), most time first.
     *
     * @return list<array{user: User, sessions: int, minutes: int}>
     */
    private function people(array $rows, bool $tutors): array
    {
        $people = [];
        foreach ($rows as $row) {
            $user = $tutors ? $row['request']->getTutor() : $row['request']->getTutee();
            $people[$user->getId()] ??= ['user' => $user, 'sessions' => 0, 'minutes' => 0];
            ++$people[$user->getId()]['sessions'];
            $people[$user->getId()]['minutes'] += $row['minutes'];
        }
        $people = array_values($people);
        usort($people, static fn (array $a, array $b): int => $b['minutes'] <=> $a['minutes']);

        return $people;
    }

    /** A cell starting with = + - @ would run as a formula in a spreadsheet: neutralize it. */
    private static function cell(string $value): string
    {
        return '' !== $value && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
