<?php

namespace App\Controller\Admin;

use App\Audit\AdminLogger;
use App\Export\AttestationService;
use App\Export\PdfRenderer;
use App\Entity\SchoolClass;
use App\Entity\TutoringRequest;
use App\Entity\User;
use App\Report\FollowUp;
use App\Report\SessionCriteria;
use App\Repository\SessionReportRepository;
use App\Repository\SubjectRepository;
use App\Repository\TutoringRequestRepository;
use App\Repository\UserRepository;
use App\Stats\ColumnChart;
use App\Stats\Filter;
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
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Follow-up of the tutoring: hours per tutor and per tutee, notions asked and
 * covered, every session with its report, what needs attention. School admins
 * see every class, class admins only theirs.
 */
#[IsGranted('ROLE_CLASS_ADMIN')]
#[AdminRoute('/follow-up', name: 'follow_up')]
final class FollowUpController extends AbstractController
{
    public const VIEWS = ['tutors' => 'Tuteurs', 'tutees' => 'Élèves', 'notions' => 'Notions', 'sessions' => 'Séances'];
    public const STATES = ['missing' => 'Fiches manquantes', 'absent' => 'Absences', 'filled' => 'Remplies'];
    public const PER_PAGE = 50;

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
        $criteria = SessionCriteria::fromFilter($filter);
        $view = $request->query->get('view');
        $view = isset(self::VIEWS[$view]) ? $view : 'tutors';
        $state = $request->query->get('state');
        $state = isset(self::STATES[$state]) ? $state : null;

        $summary = $this->followUp->summary($criteria);
        $previous = $filter->previous();
        $before = null !== $previous ? $this->followUp->summary(SessionCriteria::fromFilter($previous)) : null;
        if (0 === ($before['sessions'] ?? 0)) {
            $before = null; // nothing to compare with
        }

        $now = $clock->now();
        $tutors = 'tutors' === $view ? $this->followUp->byTutor($criteria) : [];
        $tutees = 'tutees' === $view ? $this->followUp->byTutee($criteria) : [];

        return $this->render('admin/follow_up/index.html.twig', [
            'filter' => $filter,
            'subjects' => $this->subjects->findActiveIn($filter->shownClasses()),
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
            'alerts' => $this->followUp->alerts($criteria) + [
                'unanswered' => $this->unanswered($requests, $filter, $now),
                'withoutTutor' => null === $filter->subject ? $stats->subjectsWithoutTutor($filter) : [],
            ],
            'weekChart' => self::hoursChart($this->followUp->weekly($criteria, true)),
            'tutors' => $tutors,
            'maxTutorMinutes' => max([1, ...array_column($tutors, 'minutes')]),
            'tutees' => $tutees,
            'maxTuteeMinutes' => max([1, ...array_column($tutees, 'minutes')]),
            'notions' => 'notions' === $view ? $this->followUp->notions($criteria, $filter->isMultiClass()) : [],
            'sessions' => 'sessions' === $view ? $this->followUp->page($criteria, $state, $request->query->getInt('page', 1), self::PER_PAGE) : null,
            'stateCounts' => ['filled' => $summary['filled'], 'absent' => $summary['absent'], 'missing' => $summary['missing']],
        ]);
    }

    #[AdminRoute('/person/{id}', name: 'person', options: ['requirements' => ['id' => '\d+']])]
    public function person(User $person, Request $request): Response
    {
        $filter = $this->filters->fromRequest($request, withSubject: false);
        $this->assertCanFollow($person, $filter);
        // Only the sessions of the classes this admin manages are shown.
        $scope = new Filter($filter->period, $filter->classes);
        $asTutor = SessionCriteria::fromFilter($scope, tutor: $person);
        $asTutee = SessionCriteria::fromFilter($scope, tutee: $person);
        $tutorRows = $this->followUp->sessions($asTutor);
        $tuteeRows = $this->followUp->sessions($asTutee);

        return $this->render('admin/follow_up/person.html.twig', [
            'person' => $person,
            'filter' => $filter,
            'tutor' => [
                'rows' => $tutorRows,
                'summary' => $this->followUp->summary($asTutor),
                'subjects' => $this->followUp->minutesBySubject($asTutor, true),
                'notions' => $this->followUp->notions($asTutor),
                'chart' => self::hoursChart($this->followUp->weekly($asTutor, true)),
                'tutees' => self::people($tutorRows, false),
            ],
            'tutee' => [
                'rows' => $tuteeRows,
                'summary' => $this->followUp->summary($asTutee),
                'subjects' => $this->followUp->minutesBySubject($asTutee, false),
                'notions' => $this->followUp->notions($asTutee),
                'chart' => self::hoursChart($this->followUp->weekly($asTutee, false)),
                'tutors' => self::people($tuteeRows, true),
            ],
        ]);
    }

    /** Certificate of a tutor for the period of the page. */
    #[AdminRoute('/person/{id}/attestation', name: 'attestation', options: ['requirements' => ['id' => '\d+']])]
    public function attestation(User $person, Request $request, AttestationService $attestations, PdfRenderer $pdf, AdminLogger $history): Response
    {
        $filter = $this->filters->fromRequest($request, withSubject: false);
        $this->assertCanFollow($person, $filter);
        $data = $attestations->build($person, $filter->period);
        $history->log('export.attestation', sprintf('Attestation de %s · %s · %s', $person->getFullName(), $filter->period->label, AppExtension::duration($data['minutes'])), $person->getSchoolClass());

        return $pdf->response('pdf/attestation.html.twig', $data, \App\Controller\ReportController::attestationName($person, $filter->period->label));
    }

    #[AdminRoute('/session/{id}', name: 'session', options: ['requirements' => ['id' => '\d+']])]
    public function session(TutoringRequest $session, SessionReportRepository $reports): Response
    {
        $admin = $this->getUser();
        if (!$admin instanceof User || !$admin->isAdminOf($session->getSlot()->getSchoolClass())) {
            throw new NotFoundHttpException();
        }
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
    public function export(Request $request, string $appTimezone, UserRepository $users, AdminLogger $history): Response
    {
        $person = $request->query->getInt('person') > 0 ? $users->find($request->query->getInt('person')) : null;
        $filter = $this->filters->fromRequest($request, withSubject: null === $person);
        if (null === $person) {
            $rows = $this->followUp->sessions(SessionCriteria::fromFilter($filter));
        } else {
            $this->assertCanFollow($person, $filter);
            $scope = new Filter($filter->period, $filter->classes);
            $rows = [
                ...$this->followUp->sessions(SessionCriteria::fromFilter($scope, tutor: $person)),
                ...$this->followUp->sessions(SessionCriteria::fromFilter($scope, tutee: $person)),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => $b['request']->getSlot()->getStartAt() <=> $a['request']->getSlot()->getStartAt());
        $state = $request->query->get('state');
        if (isset(self::STATES[$state])) {
            $rows = array_filter($rows, static fn (array $r): bool => $r['state'] === $state);
        }

        $history->log('export.sessions', sprintf(
            'Export CSV de %d séance%s · %s%s',
            count($rows), count($rows) > 1 ? 's' : '', $filter->period->label,
            null !== $person ? ' · '.$person->getFullName() : (null !== $filter->schoolClass ? ' · '.$filter->schoolClass->getName() : ''),
        ), $filter->schoolClass ?? $person?->getSchoolClass());

        $tz = new \DateTimeZone($appTimezone);
        $states = ['filled' => 'Remplie', 'absent' => 'Élève absent', 'missing' => 'Fiche manquante'];
        $names = static fn (iterable $notions): string => implode(', ', array_map(static fn ($n): string => $n->getName(), [...$notions]));

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Classe', 'Date', 'Début', 'Fin', 'Matière', 'Tuteur', 'Élève', 'Fiche', 'Durée (min)', 'Notions demandées', 'Notions vues', 'Avant', 'Après'], ';', '"', '');
        foreach ($rows as $row) {
            $r = $row['request'];
            $report = $row['report'];
            fputcsv($out, array_map(self::cell(...), [
                $r->getSlot()->getSchoolClass()->getLabel(),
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

    /** An admin follows the people of the classes they manage (a school admin: everyone). */
    private function assertCanFollow(User $person, Filter $filter): void
    {
        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw new NotFoundHttpException();
        }
        if ($admin->isAdmin()) {
            return;
        }
        $classes = array_merge([$person->getSchoolClass()], $person->getAdministeredClasses()->toArray());
        foreach ($classes as $schoolClass) {
            if ($schoolClass instanceof SchoolClass && in_array($schoolClass, $filter->classes, true)) {
                return;
            }
        }
        throw new NotFoundHttpException();
    }

    /** @return list<TutoringRequest> pending requests of the classes shown whose slot starts within 24 h */
    private function unanswered(TutoringRequestRepository $requests, Filter $filter, \DateTimeImmutable $now): array
    {
        return array_values(array_filter(
            $requests->findUnansweredSoon($now, $now->modify('+24 hours')),
            static fn (TutoringRequest $r): bool => in_array($r->getSlot()->getSchoolClass(), $filter->shownClasses(), true)
                && (null === $filter->subject || $r->getSubject() === $filter->subject),
        ));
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
    private static function people(array $rows, bool $tutors): array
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
