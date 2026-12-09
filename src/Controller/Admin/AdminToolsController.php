<?php

namespace App\Controller\Admin;

use App\Audit\AdminLogger;
use App\Auth\EmailPolicy;
use App\Entity\AllowedEmail;
use App\Entity\User;
use App\Planning\PlanningSynchronizer;
use App\Repository\AllowedEmailRepository;
use App\Repository\SchoolClassRepository;
use App\Repository\UserRepository;
use App\School\ClassContext;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Class list import and "read the timetable now", for the admins of a class. */
#[IsGranted('ROLE_CLASS_ADMIN')]
final class AdminToolsController extends AbstractController
{
    /**
     * Paste the list of a class (one address per line, or separated by commas / semicolons).
     * An address still in last year's (archived) class moves to this class, and so does its student.
     */
    #[Route('/admin-tools/emails', name: 'app_admin_import_emails', methods: ['GET', 'POST'])]
    public function importEmails(
        #[CurrentUser] User $admin,
        Request $request,
        EmailPolicy $policy,
        AllowedEmailRepository $allowed,
        UserRepository $users,
        SchoolClassRepository $classes,
        ClassContext $context,
        EntityManagerInterface $em,
        AdminLogger $history,
    ): Response {
        $managed = array_values(array_filter($context->managed(), static fn ($c): bool => !$c->isArchived()));
        $current = $context->current();
        $target = in_array($current, $managed, true) ? $current : ($managed[0] ?? null);
        $report = null;

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('import_emails', (string) $request->request->get('_csrf_token'))) {
            $target = $classes->find($request->request->getInt('class'));
            if (null === $target || !in_array($target, $managed, true)) {
                throw new NotFoundHttpException();
            }
            $report = ['added' => [], 'moved' => [], 'already' => [], 'elsewhere' => [], 'invalid' => []];
            $candidates = preg_split('/[\s,;]+/', (string) $request->request->get('emails'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach (array_unique(array_map(EmailPolicy::normalize(...), $candidates)) as $email) {
                $existing = $allowed->findOneByEmail($email);
                if (!$policy->hasSchoolDomain($email)) {
                    $report['invalid'][] = $email;
                } elseif (null === $existing) {
                    $em->persist(new AllowedEmail($email, $target));
                    $users->findOneByEmail($email)?->moveToClass($target);
                    $report['added'][] = $email;
                } elseif ($existing->getSchoolClass() === $target) {
                    $report['already'][] = $email;
                } elseif ($existing->getSchoolClass()->isArchived() || $admin->isAdminOf($existing->getSchoolClass())) {
                    // New school year (or a change of class): the address and its student move.
                    $existing->setSchoolClass($target);
                    $users->findOneByEmail($email)?->moveToClass($target);
                    $report['moved'][] = $email;
                } else {
                    // In another current class this admin does not manage: a school admin must decide.
                    $report['elsewhere'][] = $email.' ('.$existing->getSchoolClass()->getLabel().')';
                }
            }
            $em->flush();
            $history->log('emails.imported', sprintf(
                'Liste de %s : %d ajoutée(s), %d déplacée(s), %d déjà présente(s)',
                $target->getName(), count($report['added']), count($report['moved']), count($report['already']),
            ), $target, array_filter(['ajoutées' => $report['added'], 'déplacées' => $report['moved']]));
        }

        return $this->render('admin/import_emails.html.twig', [
            'report' => $report,
            'domain' => $policy->getDomain(),
            'classes' => $managed,
            'target' => $target,
        ]);
    }

    #[Route('/admin-tools/sync', name: 'app_admin_sync', methods: ['POST'])]
    public function syncNow(#[CurrentUser] User $admin, Request $request, PlanningSynchronizer $synchronizer, SchoolClassRepository $classes, AdminLogger $history): Response
    {
        $schoolClass = $classes->find($request->request->getInt('class'));
        if (null === $schoolClass || !$admin->isAdminOf($schoolClass)) {
            throw new NotFoundHttpException();
        }
        if ($this->isCsrfTokenValid('sync_now', (string) $request->request->get('_csrf_token'))) {
            $result = $synchronizer->sync($schoolClass);
            $history->log('planning.synced', sprintf('Planning de %s relu à la main : %s', $schoolClass->getLabel(), $result->success ? $result->eventCount.' événements' : 'échec'), $schoolClass);
            $result->success
                ? $this->addFlash('success', sprintf('Planning de %s relu : %d événements.', $schoolClass->getLabel(), $result->eventCount))
                : $this->addFlash('danger', sprintf('Échec de la lecture du planning de %s : %s', $schoolClass->getLabel(), $result->error));
        }

        return $this->redirectToRoute('admin', ['class' => $schoolClass->getId()]);
    }
}
