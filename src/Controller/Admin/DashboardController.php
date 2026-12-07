<?php

namespace App\Controller\Admin;

use App\Report\FollowUp;
use App\Repository\AllowedEmailRepository;
use App\Repository\SyncStatusRepository;
use App\Repository\TutoringRequestRepository;
use App\Repository\TutoringSlotRepository;
use App\Repository\UserRepository;
use App\Stats\FilterFactory;
use App\Stats\Filter;
use App\Stats\Trend;
use App\Stats\TutoringStats;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
final class DashboardController extends AbstractDashboardController
{
    public function __construct(
        private readonly SyncStatusRepository $syncStatuses,
        private readonly TutoringSlotRepository $slots,
        private readonly TutoringRequestRepository $requests,
        private readonly UserRepository $users,
        private readonly AllowedEmailRepository $allowedEmails,
        private readonly TutoringStats $stats,
        private readonly FollowUp $followUp,
        private readonly FilterFactory $filters,
        private readonly ClockInterface $clock,
    ) {
    }

    public function index(): Response
    {
        $now = $this->clock->now();
        $upcoming = [];
        foreach ($this->slots->findUpcoming($now, 20) as $slot) {
            $active = $this->requests->findActiveBySlot($slot);
            $upcoming[] = [
                'slot' => $slot,
                'accepted' => count(array_filter($active, static fn ($r): bool => $r->isAccepted())),
                'pending' => count(array_filter($active, static fn ($r): bool => $r->isPending())),
            ];
        }

        // The last 30 days at a glance, compared with the 30 days before.
        $month = new Filter($this->filters->period('30d'));
        $rows = $this->followUp->forFilter($month);
        $summary = $this->followUp->summary($rows);
        $before = $this->followUp->summary($this->followUp->forFilter($month->previous()));
        if (0 === $before['sessions']) {
            $before = ['tutorMinutes' => null, 'sessions' => null, 'tutees' => null, 'fillRate' => null];
        }
        $requests = $this->stats->summary($month);

        return $this->render('admin/dashboard.html.twig', [
            'sync' => $this->syncStatuses->get(),
            'upcoming' => $upcoming,
            'userCount' => $this->users->count([]),
            'tutorCount' => count(array_filter($this->users->findBy(['isActive' => true]), static fn ($u): bool => $u->isTutor())),
            'allowedCount' => $this->allowedEmails->count([]),
            'subjectsWithoutTutor' => $this->stats->subjectsWithoutTutor(),
            'month' => $summary,
            'monthRequests' => $requests,
            'trends' => [
                'minutes' => Trend::compare($summary['tutorMinutes'], $before['tutorMinutes'], 'minutes'),
                'sessions' => Trend::compare($summary['sessions'], $before['sessions']),
                'tutees' => Trend::compare($summary['tutees'], $before['tutees']),
                'fillRate' => Trend::compare($summary['fillRate'], $before['fillRate'], 'percent'),
            ],
            'alerts' => $this->followUp->alerts($rows) + [
                'unanswered' => $this->requests->findUnansweredSoon($now, $now->modify('+24 hours')),
                'withoutTutor' => $this->stats->subjectsWithoutTutor(),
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
        yield MenuItem::linkToRoute('Créer des créneaux (planning)', 'fa fa-calendar-plus', 'app_planning', ['admin' => 1]);
        yield MenuItem::section('Tutorat');
        yield MenuItem::linkTo(TutoringSlotCrudController::class, 'Créneaux', 'fa fa-clock');
        yield MenuItem::linkTo(TutoringRequestCrudController::class, 'Demandes', 'fa fa-comments');
        yield MenuItem::linkTo(SubjectCrudController::class, 'Matières', 'fa fa-book');
        yield MenuItem::linkToRoute('Notions par matière', 'fa fa-tags', 'app_notions');
        yield MenuItem::section('Classe');
        yield MenuItem::linkTo(UserCrudController::class, 'Étudiants et admins', 'fa fa-users');
        yield MenuItem::linkTo(AllowedEmailCrudController::class, 'Adresses autorisées', 'fa fa-envelope');
        yield MenuItem::linkToRoute('Importer une liste d’adresses', 'fa fa-file-import', 'app_admin_import_emails');
        yield MenuItem::section('Planning importé');
        yield MenuItem::linkTo(CalendarEventCrudController::class, 'Événements du flux', 'fa fa-list');
        yield MenuItem::section();
        yield MenuItem::linkToRoute('Retour au site', 'fa fa-arrow-left', 'app_dashboard');
    }
}
