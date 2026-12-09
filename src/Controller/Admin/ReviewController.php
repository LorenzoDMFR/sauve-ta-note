<?php

namespace App\Controller\Admin;

use App\Audit\AdminLogger;
use App\Entity\SchoolClass;
use App\Entity\User;
use App\Export\PdfRenderer;
use App\Export\ReviewBuilder;
use App\School\ClassContext;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Semester reviews of each class, as PDF documents for the school administration. */
#[IsGranted('ROLE_CLASS_ADMIN')]
#[AdminRoute('/reviews', name: 'reviews')]
final class ReviewController extends AbstractController
{
    public function __construct(
        private readonly ReviewBuilder $reviews,
        private readonly ClassContext $context,
    ) {
    }

    #[AdminRoute('/', name: 'index')]
    public function index(): Response
    {
        $lines = [];
        foreach ($this->context->managed() as $schoolClass) {
            foreach ($this->reviews->semestersOf($schoolClass) as $number => $period) {
                $lines[] = [
                    'class' => $schoolClass,
                    'semester' => $number + 1,
                    'period' => $period,
                    'figures' => $this->reviews->figures($schoolClass, $period),
                ];
            }
        }

        return $this->render('admin/reviews/index.html.twig', ['lines' => $lines]);
    }

    #[AdminRoute('/{id}/s{semester}', name: 'pdf', options: ['requirements' => ['id' => '\d+', 'semester' => '[12]']])]
    public function pdf(SchoolClass $schoolClass, int $semester, PdfRenderer $pdf, AdminLogger $history): Response
    {
        $admin = $this->getUser();
        if (!$admin instanceof User || !$admin->isAdminOf($schoolClass)) {
            throw new NotFoundHttpException();
        }
        $period = $this->reviews->semester($schoolClass, $semester);
        $history->log('export.review', sprintf('Bilan de %s · %s', $schoolClass->getName(), $period->label), $schoolClass);

        return $pdf->response(
            'pdf/review.html.twig',
            $this->reviews->build($schoolClass, $period),
            sprintf('bilan-tutorat-%s-%s-S%d.pdf', $schoolClass->getName(), $schoolClass->getSchoolYear(), $semester),
        );
    }
}
