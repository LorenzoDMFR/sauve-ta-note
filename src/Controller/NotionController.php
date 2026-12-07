<?php

namespace App\Controller;

use App\Entity\Notion;
use App\Entity\Subject;
use App\Entity\User;
use App\Report\DuplicateNotionException;
use App\Report\NotionCatalog;
use App\Report\ReportException;
use App\Report\SimilarNotionsException;
use App\Repository\NotionRepository;
use App\Repository\SubjectRepository;
use App\School\ClassContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The shared list of notions of each subject, edited by its tutors. */
final class NotionController extends AbstractController
{
    #[Route('/notions', name: 'app_notions', methods: ['GET', 'POST'])]
    public function index(
        #[CurrentUser] User $user,
        Request $request,
        SubjectRepository $subjects,
        NotionRepository $notions,
        NotionCatalog $catalog,
        ClassContext $context,
    ): Response {
        $schoolClass = $context->current();
        $taught = array_values(array_filter(
            $user->getTutorSubjects()->toArray(),
            static fn (Subject $s): bool => $s->isActive() && $s->getSchoolClass() === $schoolClass,
        ));
        // Admins of the class see every subject of the class, the ones they teach first.
        $mine = $taught;
        if ($user->isAdminOf($schoolClass)) {
            foreach ($subjects->findActive($schoolClass) as $other) {
                if (!in_array($other, $mine, true)) {
                    $mine[] = $other;
                }
            }
        }
        $subject = null;
        foreach ($mine as $candidate) {
            if ($candidate->getId() === $request->query->getInt('subject')) {
                $subject = $candidate;
            }
        }
        $subject ??= $mine[0] ?? null;

        $newName = '';
        $similar = null;
        if (null !== $subject && $request->isMethod('POST')) {
            $newName = (string) $request->request->get('name');
            if (!$this->isCsrfTokenValid('notions', (string) $request->request->get('_csrf_token'))) {
                $this->addFlash('error', 'La page a expiré, réessaie.');
            } else {
                try {
                    $notion = $catalog->add($user, $subject, $newName, $request->request->getBoolean('confirmed'));
                    $this->addFlash('success', sprintf('« %s » est ajoutée.', $notion->getName()));

                    return $this->redirectToRoute('app_notions', ['subject' => $subject->getId()]);
                } catch (DuplicateNotionException $e) {
                    $this->addFlash('error', $e->getMessage());
                } catch (SimilarNotionsException $e) {
                    $similar = $e;
                } catch (ReportException $e) {
                    $this->addFlash('error', $e->getMessage());
                }
            }
        }

        return $this->render('notion/index.html.twig', [
            'subjects' => $mine,
            'subject' => $subject,
            'notions' => $subject ? $notions->findAllBySubject($subject) : [],
            'usage' => $subject ? $notions->usageBySubject($subject) : [],
            'asks' => $subject ? $notions->requestUsageBySubject($subject) : [],
            'newName' => $newName,
            'similar' => $similar,
            'nameMax' => Notion::NAME_MAX,
        ]);
    }

    #[Route('/notions/{id}/rename', name: 'app_notion_rename', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rename(#[CurrentUser] User $user, Notion $notion, Request $request, NotionCatalog $catalog): Response
    {
        return $this->act($user, $notion, $request, $catalog, function () use ($user, $notion, $request, $catalog): string {
            $old = $notion->getName();
            $catalog->rename($user, $notion, (string) $request->request->get('name'));

            return sprintf('« %s » s’appelle maintenant « %s ».', $old, $notion->getName());
        });
    }

    #[Route('/notions/{id}/merge', name: 'app_notion_merge', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function merge(#[CurrentUser] User $user, Notion $notion, Request $request, NotionCatalog $catalog, NotionRepository $notions): Response
    {
        return $this->act($user, $notion, $request, $catalog, function () use ($user, $notion, $request, $catalog, $notions): string {
            $into = $notions->find($request->request->getInt('into'));
            if (null === $into) {
                throw new ReportException('Choisis la notion à garder.');
            }
            $name = $notion->getName();
            $catalog->merge($user, $notion, $into);

            return sprintf('« %s » est fusionnée dans « %s » : les fiches et demandes qui l’utilisaient sont à jour.', $name, $into->getName());
        });
    }

    #[Route('/notions/{id}/remove', name: 'app_notion_remove', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function remove(#[CurrentUser] User $user, Notion $notion, Request $request, NotionCatalog $catalog): Response
    {
        return $this->act($user, $notion, $request, $catalog, function () use ($user, $notion, $catalog): string {
            $name = $notion->getName();

            return $catalog->remove($user, $notion)
                ? sprintf('« %s » est supprimée.', $name)
                : sprintf('« %s » est utilisée dans des fiches ou des demandes : elle est archivée (plus proposée, mais gardée là où elle sert).', $name);
        });
    }

    #[Route('/notions/{id}/restore', name: 'app_notion_restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function restore(#[CurrentUser] User $user, Notion $notion, Request $request, NotionCatalog $catalog): Response
    {
        return $this->act($user, $notion, $request, $catalog, function () use ($user, $notion, $catalog): string {
            $catalog->restore($user, $notion);

            return sprintf('« %s » est de nouveau proposée.', $notion->getName());
        });
    }

    /** Common checks: the user must be able to edit this subject (else 404) and the CSRF token must be valid. */
    private function act(User $user, Notion $notion, Request $request, NotionCatalog $catalog, callable $action): Response
    {
        $subjectId = $notion->getSubject()->getId();
        if (!$catalog->canManage($user, $notion->getSubject())) {
            throw new NotFoundHttpException();
        }
        if (!$this->isCsrfTokenValid('notions', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'La page a expiré, réessaie.');
        } else {
            try {
                $this->addFlash('success', $action());
            } catch (ReportException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->redirectToRoute('app_notions', ['subject' => $subjectId]);
    }
}
