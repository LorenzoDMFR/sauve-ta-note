<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\SubjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class OnboardingController extends AbstractController
{
    #[Route('/welcome', name: 'app_onboarding', methods: ['GET', 'POST'])]
    public function welcome(#[CurrentUser] User $user, Request $request, SubjectRepository $subjects, EntityManagerInterface $em, ValidatorInterface $validator): Response
    {
        $allSubjects = $subjects->findActive($user->getSchoolClass());
        $errors = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('onboarding', (string) $request->request->get('_csrf_token'))) {
                $errors[] = 'La page a expiré, réessaie.';
            } else {
                $user->setFirstName((string) $request->request->get('firstName'))
                    ->setLastName((string) $request->request->get('lastName'));
                ProfileController::applySubjects($user, $allSubjects, $request->request->all('subjects'));

                foreach ($validator->validate($user) as $violation) {
                    $errors[] = $violation->getMessage();
                }
                if ([] === $errors) {
                    $user->setOnboarded(true);
                    $em->flush();
                    $this->addFlash('success', 'Bienvenue ! Le planning de la classe est déjà là.');

                    return $this->redirectToRoute('app_planning');
                }
            }
        }

        return $this->render('onboarding/index.html.twig', ['subjects' => $allSubjects, 'errors' => $errors]);
    }
}
