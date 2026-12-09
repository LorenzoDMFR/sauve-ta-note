<?php

namespace App\Controller\Admin;

use App\Entity\SchoolClass;
use App\Entity\TutoringRequest;
use App\Report\FollowUp;
use App\Report\SessionCriteria;
use App\Repository\TutoringRequestRepository;
use App\Repository\TutoringSlotRepository;
use App\School\ClassContext;
use App\Stats\FilterFactory;
use App\Stats\Trend;
use App\Stats\TutoringStats;
use Doctrine\DBAL\Connection;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Home of the admin area: the last 30 days of the class picked (or of every
 * class managed), what needs attention, the timetable feeds and the next slots.
 */
#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
final class DashboardController extends AbstractDashboardController
{
    public function __construct(
        private readonly TutoringSlotRepository $slots,
        private readonly TutoringRequestRepository $requests,
        private readonly TutoringStats $stats,
        private readonly FollowUp $followUp,
        private readonly FilterFactory $filters,
        private readonly ClassContext $context,
        private readonly Connection $db,
        private readonly RequestStack $requestStack,
        private readonly ClockInterface $clock,
    ) {
    }

    public function index(): Response
    {
        $managed = $this->context->managed();
        if ([] === $managed) {
            return $this->render('admin/dashboard.html.twig', ['managed' => []]);
        }

        // ?class=ID shows one class, ?class=all every class; by default the class picked in the class menu.
        $wanted = $this->requestStack->getCurrentRequest()?->query->get('class');
        $schoolClass = null;
        if ('all' !== $wanted) {
            foreach ($managed as $candidate) {
                if ((string) $candidate->getId() === $wanted) {
                    $schoolClass = $candidate;
                    // The site pages (planning, slot creation) follow the class picked here.
                    $this->context->select($candidate);
                }
            }
            if (null === $wanted) {
                $current = $this->context->current();
                $schoolClass = in_array($current, $managed, true) ? $current : null;
            }
        }
        if (1 === count($managed)) {
            $schoolClass = $managed[0];
        }

        $now = $this->clock->now();
        $month = $this->filters->forClasses($managed, '30d', $schoolClass);
        $criteria = SessionCriteria::fromFilter($month);
        $summary = $this->followUp->summary($criteria);
        $before = $this->followUp->summary(SessionCriteria::fromFilter($month->previous()));
        if (0 === $before['sessions']) {
            $before = ['tutorMinutes' => null, 'sessions' => null, 'tutees' => null, 'fillRate' => null];
        }
        $shown = $month->shownClasses();

        $upcoming = [];
        foreach ($this->slots->findUpcoming($shown, $now, 20) as $slot) {
            $active = $this->requests->findActiveBySlot($slot);
            $upcoming[] = [
                'slot' => $slot,
                'accepted' => count(array_filter($active, static fn ($r): bool => $r->isAccepted())),
                'pending' => count(array_filter($active, static fn ($r): bool => $r->isPending())),
            ];
        }

        return $this->render('admin/dashboard.html.twig', [
            'managed' => $managed,
            'schoolClass' => $schoolClass,
            'shown' => $shown,
            'overview' => count($managed) > 1 ? $this->overview($managed) : [],
            'upcoming' => $upcoming,
            'month' => $summary,
            'monthRequests' => $this->stats->summary($month),
            'trends' => [
                'minutes' => Trend::compare($summary['tutorMinutes'], $before['tutorMinutes'], 'minutes'),
                'sessions' => Trend::compare($summary['sessions'], $before['sessions']),
                'tutees' => Trend::compare($summary['tutees'], $before['tutees']),
                'fillRate' => Trend::compare($summary['fillRate'], $before['fillRate'], 'percent'),
            ],
            'alerts' => $this->followUp->alerts($criteria) + [
                'unanswered' => array_values(array_filter(
                    $this->requests->findUnansweredSoon($now, $now->modify('+24 hours')),
                    static fn (TutoringRequest $r): bool => in_array($r->getSlot()->getSchoolClass(), $shown, true),
                )),
                'withoutTutor' => $this->stats->subjectsWithoutTutor($month),
            ],
        ]);
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('Sauve Ta Note · admin')
            ->setLocales(['fr'])
            ->renderContentMaximized()
            // The site has no dark theme: keep the admin light too (charts use light colors).
            ->disableDarkMode();
    }

    public function configureAssets(): Assets
    {
        return Assets::new()->addAssetMapperEntry('admin');
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('Tableau de bord', 'fa fa-gauge');
        yield MenuItem::linkTo(FollowUpController::class, 'Suivi du tutorat', 'fa fa-clipboard-check')->setAction('index');
        yield MenuItem::linkTo(StatsController::class, 'Statistiques', 'fa fa-chart-column')->setAction('index');
        yield MenuItem::linkTo(ReviewController::class, 'Bilans (PDF)', 'fa fa-file-pdf')->setAction('index');
        yield MenuItem::linkToRoute('Créer des créneaux (planning)', 'fa fa-calendar-plus', 'app_planning', ['admin' => 1]);
        yield MenuItem::section('Tutorat');
        yield MenuItem::linkTo(TutoringSlotCrudController::class, 'Créneaux', 'fa fa-clock');
        yield MenuItem::linkTo(TutoringRequestCrudController::class, 'Demandes', 'fa fa-comments');
        yield MenuItem::linkTo(SubjectCrudController::class, 'Matières', 'fa fa-book');
        yield MenuItem::linkToRoute('Notions par matière', 'fa fa-tags', 'app_notions');
        yield MenuItem::section('Classes');
        yield MenuItem::linkTo(SchoolClassCrudController::class, 'Classes et admins', 'fa fa-school')->setPermission('ROLE_ADMIN');
        yield MenuItem::linkTo(UserCrudController::class, 'Étudiants et admins', 'fa fa-users');
        yield MenuItem::linkTo(AllowedEmailCrudController::class, 'Listes des classes', 'fa fa-envelope');
        yield MenuItem::linkToRoute('Importer une liste d’adresses', 'fa fa-file-import', 'app_admin_import_emails');
        yield MenuItem::linkTo(AdminLogCrudController::class, 'Historique des admins', 'fa fa-clock-rotate-left');
        yield MenuItem::section('Planning importé');
        yield MenuItem::linkTo(CalendarEventCrudController::class, 'Événements du flux', 'fa fa-list');
        yield MenuItem::section();
        yield MenuItem::linkToRoute('Retour au site', 'fa fa-arrow-left', 'app_dashboard');
    }

    /**
     * One line per class for admins of several classes: people, tutors,
     * the last 30 days and the health of the timetable feed.
     *
     * @param list<SchoolClass> $classes
     *
     * @return list<array{class: SchoolClass, students: int, tutors: int, summary: array}>
     */
    private function overview(array $classes): array
    {
        $ids = implode(', ', array_map(static fn (SchoolClass $c): int => (int) $c->getId(), $classes));
        $students = $this->db->fetchAllKeyValue("SELECT school_class_id, COUNT(*) FROM app_user WHERE is_active AND school_class_id IN ($ids) GROUP BY school_class_id");
        $tutors = $this->db->fetchAllKeyValue(
            "SELECT sub.school_class_id, COUNT(DISTINCT uts.user_id) FROM user_tutor_subject uts
             JOIN subject sub ON sub.id = uts.subject_id JOIN app_user u ON u.id = uts.user_id
             WHERE u.is_active AND sub.school_class_id IN ($ids) GROUP BY sub.school_class_id",
        );

        $lines = [];
        foreach ($classes as $schoolClass) {
            $id = $schoolClass->getId();
            $lines[] = [
                'class' => $schoolClass,
                'students' => (int) ($students[$id] ?? 0),
                'tutors' => (int) ($tutors[$id] ?? 0),
                'summary' => $this->followUp->summary(SessionCriteria::fromFilter($this->filters->forClasses($classes, '30d', $schoolClass))),
            ];
        }

        return $lines;
    }
}
