<?php

namespace App\Controller;

use App\Entity\Notion;
use App\Entity\SessionReport;
use App\Entity\TutoringRequest;
use App\Entity\User;
use App\Report\DuplicateNotionException;
use App\Report\FollowUp;
use App\Report\NotionCatalog;
use App\Report\ReportException;
use App\Report\ReportService;
use App\Report\SessionCriteria;
use App\Export\AttestationService;
use App\Export\PdfRenderer;
use App\Stats\FilterFactory;
use App\Report\SimilarNotionsException;
use App\Repository\NotionRepository;
use App\Repository\SessionReportRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Session reports: the list, the form the tutor fills, the read-only view. */
final class ReportController extends AbstractController
{
    #[Route('/reports', name: 'app_reports', methods: ['GET'])]
    public function index(#[CurrentUser] User $user, Request $request, FollowUp $followUp): Response
    {
        $given = $followUp->sessions(SessionCriteria::forPerson(tutor: $user));
        $received = $followUp->sessions(SessionCriteria::forPerson(tutee: $user));
        $toFill = array_reverse(array_values(array_filter($given, static fn (array $r): bool => 'missing' === $r['state'])));

        $tab = $request->query->get('tab');
        if (!in_array($tab, ['given', 'received'], true)) {
            $tab = ($user->isTutor() || [] !== $given) ? 'given' : 'received';
        }

        return $this->render('report/index.html.twig', [
            'tab' => $tab,
            'toFill' => $toFill,
            'given' => array_values(array_filter($given, static fn (array $r): bool => 'missing' !== $r['state'])),
            'received' => $received,
            'givenSummary' => $followUp->summary(SessionCriteria::forPerson(tutor: $user)),
            'receivedSummary' => $followUp->summary(SessionCriteria::forPerson(tutee: $user)),
        ]);
    }

    /** The tutor's own certificate: ?period=year (default), s1, s2 or all. */
    #[Route('/reports/attestation', name: 'app_report_attestation', methods: ['GET'])]
    public function attestation(#[CurrentUser] User $user, Request $request, FilterFactory $filters, AttestationService $attestations, PdfRenderer $pdf): Response
    {
        $key = $request->query->get('period');
        $period = $filters->period(in_array($key, ['year', 's1', 's2', 'all'], true) ? $key : 'year');

        return $pdf->response('pdf/attestation.html.twig', $attestations->build($user, $period), self::attestationName($user, $period->label));
    }

    #[Route('/attestation/verify/{code}', name: 'app_attestation_verify', requirements: ['code' => '[A-Za-z0-9._-]{20,120}'], methods: ['GET'])]
    public function verify(string $code, AttestationService $attestations): Response
    {
        return $this->render('attestation/verify.html.twig', ['result' => $attestations->verify($code), 'code' => $code]);
    }

    public static function attestationName(User $tutor, string $period): string
    {
        return sprintf('attestation-tutorat-%s-%s.pdf', $tutor->getFullName(), $period);
    }

    #[Route('/reports/{id}', name: 'app_report_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(#[CurrentUser] User $user, TutoringRequest $session, ReportService $service, SessionReportRepository $reports): Response
    {
        if (!$service->canView($user, $session)) {
            throw new NotFoundHttpException();
        }

        return $this->render('report/show.html.twig', [
            'session' => $session,
            'report' => $reports->findOneByRequest($session),
            'canFill' => $service->canFill($user, $session),
        ]);
    }

    #[Route('/reports/{id}/fill', name: 'app_report_fill', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function fill(
        #[CurrentUser] User $user,
        TutoringRequest $session,
        Request $request,
        ReportService $service,
        NotionCatalog $catalog,
        NotionRepository $notions,
        SessionReportRepository $reports,
    ): Response {
        if ($session->getTutor() !== $user) {
            throw new NotFoundHttpException();
        }
        if (!$service->canFill($user, $session)) {
            $this->addFlash('error', 'La fiche se remplit une fois la séance terminée.');

            return $this->redirectToRoute('app_reports');
        }

        $report = $reports->findOneByRequest($session);
        $subject = $session->getSubject();
        $form = [
            'absent' => $report?->isTuteeAbsent() ?? false,
            'minutes' => $report?->getDurationMinutes() ?: $session->getSlot()->getDurationMinutes(),
            // A new report starts with the notions the tutee asked for when booking.
            'notions' => array_map(static fn (Notion $n): int => (int) $n->getId(), $report
                ? $report->getNotions()->toArray()
                : array_filter($session->getNotions()->toArray(), static fn (Notion $n): bool => !$n->isArchived())),
            'before' => $report?->getBefore() ?? '',
            'after' => $report?->getAfter() ?? '',
            'newNotion' => '',
        ];
        $errors = [];
        $notice = null;
        $similar = null;

        if ($request->isMethod('POST')) {
            $post = $request->request;
            $form = [
                'absent' => '1' === $post->get('absent'),
                'minutes' => $post->getInt('minutes'),
                'notions' => array_values(array_unique(array_map('intval', $post->all('notions')))),
                'before' => (string) $post->get('before'),
                'after' => (string) $post->get('after'),
                'newNotion' => (string) $post->get('new_notion'),
            ];
            $action = (string) $post->get('action', 'save');
            if ('enter' === $action) {
                // Enter pressed in a text field: add the typed notion, never save by accident.
                $action = '' === trim($form['newNotion']) ? 'none' : 'add';
            }

            if (!$this->isCsrfTokenValid('report_'.$session->getId(), (string) $post->get('_csrf_token'))) {
                $errors[] = 'La page a expiré, réessaie.';
            } elseif ('' !== (string) $post->get('pick')) {
                // "Did you mean...?": the user picked an existing notion instead of adding a new one.
                $form['notions'][] = $post->getInt('pick');
                $form['newNotion'] = '';
            } elseif ('none' === $action) {
                // Nothing to do: show the form again as it was.
            } elseif (in_array($action, ['add', 'add_confirmed'], true)) {
                try {
                    $notion = $catalog->add($user, $subject, $form['newNotion'], 'add_confirmed' === $action);
                    $form['notions'][] = $notion->getId();
                    $notice = sprintf('« %s » est ajoutée à la liste de %s et cochée.', $notion->getName(), $subject->getName());
                    $form['newNotion'] = '';
                } catch (DuplicateNotionException $e) {
                    $form['notions'][] = $e->existing->getId();
                    $notice = sprintf('« %s » était déjà dans la liste : elle est cochée.', $e->existing->getName());
                    $form['newNotion'] = '';
                } catch (SimilarNotionsException $e) {
                    $similar = $e;
                } catch (ReportException $e) {
                    $errors[] = $e->getMessage();
                }
            } else {
                $selected = [] === $form['notions'] ? [] : $notions->findBy(['id' => $form['notions']]);
                try {
                    $isNew = null === $report;
                    $service->save($user, $session, $form['absent'], $form['minutes'], $selected, $form['before'], $form['after']);
                    $this->addFlash('success', $isNew ? 'Fiche enregistrée, merci !' : 'Fiche modifiée.');
                    if ($isNew) {
                        $this->addFlash('confetti', '1');
                    }

                    return $this->redirectToRoute('app_reports');
                } catch (ReportException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }

        // Offered notions: the active ones, plus archived ones already on this report.
        $offered = $notions->findActiveBySubject($subject);
        foreach ($report?->getNotions() ?? [] as $notion) {
            if ($notion->isArchived()) {
                $offered[] = $notion;
            }
        }
        $usage = $notions->usageBySubject($subject);

        return $this->render('report/fill.html.twig', [
            'session' => $session,
            'report' => $report,
            'form' => $form,
            'offered' => $offered,
            'usage' => $usage,
            'asked' => array_map(static fn (Notion $n): int => (int) $n->getId(), $session->getNotions()->toArray()),
            'errors' => $errors,
            'notice' => $notice,
            'similar' => $similar,
            'canManage' => $catalog->canManage($user, $subject),
            'durations' => range(SessionReport::DURATION_STEP, SessionReport::DURATION_MAX, SessionReport::DURATION_STEP),
            'textMax' => SessionReport::TEXT_MAX,
        ]);
    }
}
