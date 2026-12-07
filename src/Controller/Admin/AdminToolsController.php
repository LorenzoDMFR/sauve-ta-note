<?php

namespace App\Controller\Admin;

use App\Auth\EmailPolicy;
use App\Entity\AllowedEmail;
use App\Planning\PlanningSynchronizer;
use App\Repository\AllowedEmailRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminToolsController extends AbstractController
{
    /** Paste the class list (one address per line, or separated by commas / semicolons). */
    #[Route('/admin-tools/emails', name: 'app_admin_import_emails', methods: ['GET', 'POST'])]
    public function importEmails(Request $request, EmailPolicy $policy, AllowedEmailRepository $allowed, EntityManagerInterface $em): Response
    {
        $report = null;
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('import_emails', (string) $request->request->get('_csrf_token'))) {
            $report = ['added' => [], 'already' => [], 'invalid' => []];
            $candidates = preg_split('/[\s,;]+/', (string) $request->request->get('emails'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach (array_unique(array_map(EmailPolicy::normalize(...), $candidates)) as $email) {
                if (!$policy->hasSchoolDomain($email)) {
                    $report['invalid'][] = $email;
                } elseif ($allowed->contains($email)) {
                    $report['already'][] = $email;
                } else {
                    $em->persist(new AllowedEmail($email));
                    $report['added'][] = $email;
                }
            }
            $em->flush();
        }

        return $this->render('admin/import_emails.html.twig', ['report' => $report, 'domain' => $policy->getDomain()]);
    }

    #[Route('/admin-tools/sync', name: 'app_admin_sync', methods: ['POST'])]
    public function syncNow(Request $request, PlanningSynchronizer $synchronizer): Response
    {
        if ($this->isCsrfTokenValid('sync_now', (string) $request->request->get('_csrf_token'))) {
            $result = $synchronizer->sync();
            $result->success
                ? $this->addFlash('success', sprintf('Planning relu : %d événements.', $result->eventCount))
                : $this->addFlash('danger', 'Échec de la lecture du planning : '.$result->error);
        }

        return $this->redirectToRoute('admin');
    }
}
