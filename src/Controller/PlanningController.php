<?php

namespace App\Controller;

use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Repository\SchoolClassRepository;
use App\School\ClassContext;
use App\Planning\WeekGrid;
use App\Tutoring\SlotManager;
use App\Tutoring\TutoringException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class PlanningController extends AbstractController
{
    public function __construct(private readonly string $appTimezone)
    {
    }

    #[Route('/planning', name: 'app_planning', methods: ['GET'])]
    public function week(#[CurrentUser] User $user, Request $request, WeekGrid $grid, ClassContext $context): Response
    {
        $schoolClass = $context->current();
        $canAdmin = $user->isAdminOf($schoolClass) && !$schoolClass->isArchived();
        $adminMode = $request->query->getBoolean('admin') && $canAdmin;
        $monday = $grid->mondayOf($request->query->get('week'));

        return $this->render('planning/week.html.twig', [
            'week' => $grid->build($user, $schoolClass, $monday, $adminMode),
            'schoolClass' => $schoolClass,
            'canAdmin' => $canAdmin,
            'adminMode' => $adminMode,
            'pxPerHour' => WeekGrid::PX_PER_HOUR,
            'startHour' => WeekGrid::START_HOUR,
        ]);
    }

    #[Route('/admin-slots/new', name: 'app_slot_create', methods: ['POST'])]
    #[IsGranted('ROLE_CLASS_ADMIN')]
    public function create(#[CurrentUser] User $user, Request $request, SlotManager $slots, SchoolClassRepository $classes): Response
    {
        $week = (string) $request->request->get('week');
        if (!$this->isCsrfTokenValid('slot_admin', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'La page a expiré, réessaie.');

            return $this->redirectToRoute('app_planning', ['week' => $week, 'admin' => 1]);
        }

        $tz = new \DateTimeZone($this->appTimezone);
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', (string) $request->request->get('start'), $tz);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', (string) $request->request->get('end'), $tz);

        try {
            if (false === $start || false === $end) {
                throw new TutoringException('Heures invalides.');
            }
            // The class is in the form: the admin may have switched class in another tab meanwhile.
            $schoolClass = $classes->find($request->request->getInt('class'));
            if (null === $schoolClass) {
                throw new TutoringException('Classe inconnue.');
            }
            $slots->create($user, $schoolClass, $start, $end, (string) $request->request->get('room'), $request->request->getBoolean('from_event'));
            $this->addFlash('success', 'Créneau créé : toute la classe le voit en bleu.');
        } catch (TutoringException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_planning', ['week' => $week, 'admin' => 1]);
    }

    #[Route('/admin-slots/{id}/room', name: 'app_slot_room', methods: ['POST'])]
    #[IsGranted('ROLE_CLASS_ADMIN')]
    public function room(#[CurrentUser] User $user, TutoringSlot $slot, Request $request, SlotManager $slots): Response
    {
        if ($this->isCsrfTokenValid('slot_admin', (string) $request->request->get('_csrf_token'))) {
            $slots->updateRoom($user, $slot, (string) $request->request->get('room'));
            $this->addFlash('success', 'Salle mise à jour.');
        }

        return $this->redirectBack($request, $slot);
    }

    #[Route('/admin-slots/{id}/cancel', name: 'app_slot_cancel', methods: ['POST'])]
    #[IsGranted('ROLE_CLASS_ADMIN')]
    public function cancel(#[CurrentUser] User $user, TutoringSlot $slot, Request $request, SlotManager $slots): Response
    {
        if ($this->isCsrfTokenValid('slot_admin', (string) $request->request->get('_csrf_token'))) {
            $count = $slots->cancel($user, $slot);
            $this->addFlash('success', 0 === $count
                ? 'Créneau supprimé.'
                : sprintf('Créneau supprimé. %d demande%s annulée%s, les personnes sont prévenues par mail.', $count, $count > 1 ? 's' : '', $count > 1 ? 's' : ''));
        }

        return $this->redirectBack($request, $slot);
    }

    #[Route('/admin-slots/{id}/keep', name: 'app_slot_keep', methods: ['POST'])]
    #[IsGranted('ROLE_CLASS_ADMIN')]
    public function keep(#[CurrentUser] User $user, TutoringSlot $slot, Request $request, SlotManager $slots): Response
    {
        if ($this->isCsrfTokenValid('slot_admin', (string) $request->request->get('_csrf_token'))) {
            $slots->acknowledgeConflict($user, $slot);
            $this->addFlash('success', 'Créneau gardé malgré le cours.');
        }

        return $this->redirectBack($request, $slot);
    }

    private function redirectBack(Request $request, TutoringSlot $slot): Response
    {
        if ('admin' === $request->request->get('back')) {
            return $this->redirectToRoute('admin');
        }
        $week = $slot->getStartAt()->setTimezone(new \DateTimeZone($this->appTimezone))->modify('monday this week')->format('Y-m-d');

        return $this->redirectToRoute('app_planning', ['week' => $week, 'admin' => 1]);
    }
}
