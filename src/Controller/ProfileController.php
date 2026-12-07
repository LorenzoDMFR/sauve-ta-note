<?php

namespace App\Controller;

use App\Entity\Subject;
use App\Entity\User;
use App\Mail\AppMailer;
use App\Repository\SubjectRepository;
use App\Repository\TutoringRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ProfileController extends AbstractController
{
    #[Route('/profile', name: 'app_profile', methods: ['GET', 'POST'])]
    public function edit(#[CurrentUser] User $user, Request $request, SubjectRepository $subjects, EntityManagerInterface $em, ValidatorInterface $validator): Response
    {
        // A student teaches in their own class only.
        $allSubjects = $subjects->findActive($user->getSchoolClass());
        $errors = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('profile', (string) $request->request->get('_csrf_token'))) {
                $errors[] = 'La page a expiré, réessaie.';
            } else {
                $form = $request->request;
                $user->setFirstName((string) $form->get('firstName'))
                    ->setLastName((string) $form->get('lastName'))
                    ->setBio((string) $form->get('bio'))
                    ->setSeatsPerSlot($form->getInt('seatsPerSlot', 1))
                    ->setIsPaused(!$form->getBoolean('available'))
                    ->setNotifyNewRequest($form->getBoolean('notifyNewRequest'))
                    ->setNotifyAnswers($form->getBoolean('notifyAnswers'))
                    ->setNotifyReports($form->getBoolean('notifyReports'));
                self::applySubjects($user, $allSubjects, $form->all('subjects'));

                foreach ($validator->validate($user) as $violation) {
                    $errors[] = $violation->getMessage();
                }
                if ([] === $errors) {
                    $em->flush();
                    $this->addFlash('success', 'Profil enregistré.');

                    return $this->redirectToRoute('app_profile');
                }
                $em->refresh($user);
            }
        }

        return $this->render('profile/edit.html.twig', ['subjects' => $allSubjects, 'errors' => $errors, 'maxSeats' => User::MAX_SEATS]);
    }

    #[Route('/profile/delete', name: 'app_profile_delete', methods: ['POST'])]
    public function delete(
        #[CurrentUser] User $user,
        Request $request,
        TutoringRequestRepository $requests,
        EntityManagerInterface $em,
        AppMailer $mailer,
        ClockInterface $clock,
    ): Response {
        if (!$this->isCsrfTokenValid('delete_account', (string) $request->request->get('_csrf_token')) || !$request->request->getBoolean('confirm')) {
            $this->addFlash('error', 'Coche la case de confirmation pour supprimer ton compte.');

            return $this->redirectToRoute('app_profile');
        }

        // Warn the other person of every upcoming request before everything is deleted.
        $now = $clock->now();
        foreach (array_merge($requests->findSent($user), $requests->findReceived($user)) as $r) {
            if ($r->isActive() && !$r->getSlot()->hasStarted($now)) {
                $r->cancel($r->getTutee() === $user ? 'tutee' : 'tutor', 'Compte supprimé.');
                $mailer->requestCancelled($r, $user);
            }
        }

        // Requests are deleted by the database (ON DELETE CASCADE).
        $em->remove($user);
        $em->flush();

        $request->getSession()->invalidate();
        $this->container->get('security.token_storage')->setToken(null);
        $response = $this->redirectToRoute('app_home');
        $response->headers->clearCookie('REMEMBERME');

        return $response;
    }

    /**
     * @param list<Subject>      $allSubjects
     * @param array<int, string> $selectedIds
     */
    public static function applySubjects(User $user, array $allSubjects, array $selectedIds): void
    {
        $selected = array_map('intval', $selectedIds);
        foreach ($allSubjects as $subject) {
            in_array($subject->getId(), $selected, true) ? $user->addTutorSubject($subject) : $user->removeTutorSubject($subject);
        }
    }

    public static function getSubscribedServices(): array
    {
        return parent::getSubscribedServices() + ['security.token_storage' => '?Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface'];
    }
}
