<?php

namespace App\Controller;

use App\Entity\TutoringRequest;
use App\Entity\TutoringSlot;
use App\Entity\User;
use App\Repository\NotionRepository;
use App\Repository\SubjectRepository;
use App\Repository\TutoringRequestRepository;
use App\Repository\UserRepository;
use App\Tutoring\RequestService;
use App\Tutoring\TutorFinder;
use App\Tutoring\TutoringException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The page of one tutoring slot: book a tutor, or see what you already have on it. */
final class SlotController extends AbstractController
{
    #[Route('/slots/{id}', name: 'app_slot', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(
        #[CurrentUser] User $user,
        TutoringSlot $slot,
        Request $request,
        SubjectRepository $subjects,
        TutoringRequestRepository $requests,
        TutorFinder $finder,
        NotionRepository $notions,
        ClockInterface $clock,
    ): Response {
        // A slot belongs to a class: other classes do not even know it exists.
        if (!$user->canSee($slot->getSchoolClass())) {
            throw new NotFoundHttpException();
        }
        if ($slot->isCancelled()) {
            $this->addFlash('error', 'Ce créneau a été supprimé.');

            return $this->redirectToRoute('app_planning');
        }

        $now = $clock->now();
        $activeSubjects = $subjects->findActive($slot->getSchoolClass());
        // Only members of the class book, and never in an archived class (admins of other classes only look).
        $isMember = $user->getSchoolClass() === $slot->getSchoolClass() && !$slot->getSchoolClass()->isArchived();
        $subject = null;
        foreach ($activeSubjects as $candidate) {
            if ($candidate->getId() === $request->query->getInt('subject')) {
                $subject = $candidate;
            }
        }

        $deadline = $now->modify(sprintf('+%d hours', RequestService::REQUEST_DEADLINE_HOURS));
        // What was typed before a refused request, so nothing has to be typed again.
        $draft = $request->getSession()->remove(self::draftKey($slot)) ?? [];
        if (($draft['subject'] ?? null) !== $subject?->getId()) {
            $draft = [];
        }

        return $this->render('slot/show.html.twig', [
            'slot' => $slot,
            'myRequest' => $requests->findActiveAsTutee($user, $slot),
            'asTutor' => $requests->findActiveForTutorOnSlot($user, $slot),
            'subjects' => $activeSubjects,
            'subject' => $subject,
            'tutors' => null !== $subject ? $finder->tutorsFor($slot, $subject, $user) : [],
            'offered' => null !== $subject ? $notions->findActiveBySubject($subject) : [],
            'draft' => $draft + ['tutor' => null, 'message' => '', 'notions' => []],
            'notionsMax' => TutoringRequest::NOTIONS_MAX,
            'canBook' => $isMember && $slot->getStartAt() > $deadline,
            'isMember' => $isMember,
            'isPast' => $slot->hasStarted($now),
        ]);
    }

    #[Route('/slots/{id}/request', name: 'app_slot_request', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function book(
        #[CurrentUser] User $user,
        TutoringSlot $slot,
        Request $request,
        SubjectRepository $subjects,
        UserRepository $users,
        NotionRepository $notions,
        RequestService $service,
    ): Response {
        $post = $request->request;
        $subjectId = $post->getInt('subject');
        $notionIds = array_values(array_unique(array_filter(array_map('intval', $post->all('notions')))));
        $message = mb_substr((string) $post->get('message'), 0, TutoringRequest::MESSAGE_MAX);
        $request->getSession()->set(self::draftKey($slot), [
            'subject' => $subjectId,
            'tutor' => $post->getInt('tutor'),
            'message' => $message,
            'notions' => $notionIds,
        ]);
        if (!$this->isCsrfTokenValid('request_create', (string) $post->get('_csrf_token'))) {
            $this->addFlash('error', 'La page a expiré, réessaie.');

            return $this->redirectToRoute('app_slot', ['id' => $slot->getId(), 'subject' => $subjectId]);
        }

        $subject = $subjects->find($subjectId);
        $tutor = $users->find($post->getInt('tutor'));
        $selected = [] === $notionIds ? [] : $notions->findBy(['id' => $notionIds]);
        try {
            if (null === $subject || null === $tutor) {
                throw new TutoringException('Choisis une matière et un tuteur.');
            }
            if (count($selected) !== count($notionIds)) {
                throw new TutoringException('Une des notions cochées n’existe plus. Vérifie ta sélection.');
            }
            $service->create($user, $slot, $subject, $tutor, $message, $selected);
            $request->getSession()->remove(self::draftKey($slot));
            $this->addFlash('success', sprintf('Demande envoyée à %s. Tu recevras un mail dès sa réponse.', $tutor->getFirstName()));
            $this->addFlash('confetti', '1');

            return $this->redirectToRoute('app_requests', ['tab' => 'sent']);
        } catch (TutoringException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_slot', ['id' => $slot->getId(), 'subject' => $subjectId]);
        }
    }

    private static function draftKey(TutoringSlot $slot): string
    {
        return 'booking_draft_'.$slot->getId();
    }

    #[Route('/slots/{id}/unavailable', name: 'app_slot_unavailable', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleUnavailable(#[CurrentUser] User $user, TutoringSlot $slot, Request $request, EntityManagerInterface $em): Response
    {
        if ($user->getSchoolClass() !== $slot->getSchoolClass()) {
            throw new NotFoundHttpException();
        }
        if ($this->isCsrfTokenValid('unavailable', (string) $request->request->get('_csrf_token'))) {
            $now = $user->toggleUnavailable($slot);
            $em->flush();
            $this->addFlash('success', $now
                ? 'Noté : tu n’apparais plus comme tuteur sur ce créneau.'
                : 'Tu apparais de nouveau comme tuteur sur ce créneau.');
        }

        return $this->redirectToRoute('app_slot', ['id' => $slot->getId()]);
    }
}
