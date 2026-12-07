<?php

namespace App\Controller;

use App\Entity\User;
use App\School\ClassContext;
use App\Repository\TutoringRequestRepository;
use App\Repository\TutoringSlotRepository;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class DashboardController extends AbstractController
{
    #[Route('/dashboard', name: 'app_dashboard', methods: ['GET'])]
    public function index(#[CurrentUser] User $user, TutoringRequestRepository $requests, TutoringSlotRepository $slots, ClassContext $context, ClockInterface $clock): Response
    {
        $now = $clock->now();
        $received = array_values(array_filter(
            $requests->findReceived($user),
            static fn ($r): bool => $r->isPending() && !$r->getSlot()->hasStarted($now),
        ));
        $sent = array_slice(array_values(array_filter(
            $requests->findSent($user),
            static fn ($r): bool => $r->isActive() && !$r->getSlot()->isOver($now),
        )), 0, 5);

        return $this->render('dashboard/index.html.twig', [
            'sessions' => $requests->findUpcomingSessions($user, $now, 3),
            'received' => array_slice($received, 0, 3),
            'receivedCount' => count($received),
            'sent' => $sent,
            'nextSlot' => $slots->findNextOpen($context->current(), $now),
        ]);
    }
}
