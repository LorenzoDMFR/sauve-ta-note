<?php

namespace App\Controller\Admin;

use App\Repository\SubjectRepository;
use App\Stats\ColumnChart;
use App\Stats\FilterFactory;
use App\Stats\Trend;
use App\Stats\TutoringStats;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Admin statistics of the admin's classes: demand and supply per subject, per week, notions asked, most active tutors. */
#[IsGranted('ROLE_CLASS_ADMIN')]
#[AdminRoute('/stats', name: 'stats')]
final class StatsController extends AbstractController
{
    #[AdminRoute('/', name: 'index')]
    public function index(Request $request, TutoringStats $stats, FilterFactory $filters, SubjectRepository $subjects): Response
    {
        $filter = $filters->fromRequest($request);
        $previous = $filter->previous();
        $summary = $stats->summary($filter);
        $before = null !== $previous ? $stats->summary($previous) : null;
        if (0 === ($before['requests'] ?? 0)) {
            $before = null; // nothing to compare with (e.g. last year, before the site existed)
        }

        $demand = $stats->bySubject($filter);
        $weekly = $stats->weekly($filter);
        $tutors = $stats->topTutors($filter);

        return $this->render('admin/stats.html.twig', [
            'filter' => $filter,
            'subjects' => $subjects->findActiveIn($filter->shownClasses()),
            'summary' => $summary,
            'previousLabel' => null !== $before ? $filter->period->previousLabel : null,
            'trends' => [
                'requests' => Trend::compare($summary['requests'], $before['requests'] ?? null),
                'sessions' => Trend::compare($summary['sessions'], $before['sessions'] ?? null),
                'tutees' => Trend::compare($summary['tutees'], $before['tutees'] ?? null),
                'hours' => Trend::compare($summary['hours'] * 60, null !== $before ? $before['hours'] * 60 : null, 'minutes'),
                'acceptance' => Trend::compare($summary['acceptanceRate'], $before['acceptanceRate'] ?? null, 'percent'),
                'unmet' => Trend::compare($summary['unmet'], $before['unmet'] ?? null, higherIsBetter: false),
            ],
            'demand' => $demand,
            'maxDemand' => max([1, ...array_column($demand, 'requests')]),
            'weekChart' => ColumnChart::build(array_map(static fn (array $w): array => [
                'label' => $w['week']->format('d/m'),
                'value' => $w['sessions'],
                'title' => sprintf('Semaine du %s : %d séance%s', $w['week']->format('d/m/Y'), $w['sessions'], $w['sessions'] > 1 ? 's' : ''),
            ], $weekly)),
            'weekCount' => count($weekly),
            'notions' => $stats->requestedNotions($filter),
            'tutors' => $tutors,
            'maxHours' => max([1, ...array_column($tutors, 'hours')]),
            'withoutTutor' => $stats->subjectsWithoutTutor($filter),
        ]);
    }
}
