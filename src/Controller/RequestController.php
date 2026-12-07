<?php

namespace App\Controller;

use App\Entity\TutoringRequest;
use App\Entity\User;
use App\Repository\TutoringRequestRepository;
use App\Tutoring\RequestService;
use App\Tutoring\TutoringException;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class RequestController extends AbstractController
{
    #[Route('/requests', name: 'app_requests', methods: ['GET'])]
    public function index(#[CurrentUser] User $user, Request $request, TutoringRequestRepository $requests, ClockInterface $clock): Response
    {
        $tab = 'sent' === $request->query->get('tab') ? 'sent' : 'received';
        $now = $clock->now();
        $received = $requests->findReceived($user);

        return $this->render('request/index.html.twig', [
            'tab' => $tab,
            'received' => $received,
            'sent' => $requests->findSent($user),
            'pendingCount' => count(array_filter($received, static fn (TutoringRequest $r): bool => $r->isPending() && !$r->getSlot()->hasStarted($now))),
            'now' => $now,
        ]);
    }

    #[Route('/requests/{id}/accept', name: 'app_request_accept', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function accept(#[CurrentUser] User $user, TutoringRequest $tutoringRequest, Request $request, RequestService $service): Response
    {
        return $this->act($user, $tutoringRequest, $request, function () use ($service, $tutoringRequest, $user, $request): string {
            $service->accept($tutoringRequest, $user, (string) $request->request->get('place'));
            $this->addFlash('confetti', '1');

            return sprintf('Demande acceptée. %s a reçu un mail.', $tutoringRequest->getTutee()->getFirstName());
        }, 'received');
    }

    #[Route('/requests/{id}/decline', name: 'app_request_decline', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function decline(#[CurrentUser] User $user, TutoringRequest $tutoringRequest, Request $request, RequestService $service): Response
    {
        return $this->act($user, $tutoringRequest, $request, function () use ($service, $tutoringRequest, $user, $request): string {
            $service->decline($tutoringRequest, $user, (string) $request->request->get('reason'));

            return 'Demande refusée.';
        }, 'received');
    }

    #[Route('/requests/{id}/cancel', name: 'app_request_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancel(#[CurrentUser] User $user, TutoringRequest $tutoringRequest, Request $request, RequestService $service): Response
    {
        $tab = $tutoringRequest->getTutee() === $user ? 'sent' : 'received';

        return $this->act($user, $tutoringRequest, $request, function () use ($service, $tutoringRequest, $user, $request): string {
            $service->cancel($tutoringRequest, $user, (string) $request->request->get('reason'));

            return 'Annulé. L’autre personne a reçu un mail.';
        }, $tab);
    }

    /** Common checks: the request must concern the user (else 404) and the CSRF token must be valid. */
    private function act(User $user, TutoringRequest $tutoringRequest, Request $request, callable $action, string $tab): Response
    {
        if (!$tutoringRequest->involves($user)) {
            throw new NotFoundHttpException();
        }
        if (!$this->isCsrfTokenValid('request_'.$tutoringRequest->getId(), (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'La page a expiré, réessaie.');
        } else {
            try {
                $this->addFlash('success', $action());
            } catch (TutoringException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        $back = (string) $request->request->get('back');

        return 'dashboard' === $back ? $this->redirectToRoute('app_dashboard') : $this->redirectToRoute('app_requests', ['tab' => $tab]);
    }
}
