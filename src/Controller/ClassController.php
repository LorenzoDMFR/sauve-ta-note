<?php

namespace App\Controller;

use App\Repository\SchoolClassRepository;
use App\School\ClassContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Class menu (admins of several classes) and the page shown to a student without a class. */
final class ClassController extends AbstractController
{
    #[Route('/class/select', name: 'app_class_select', methods: ['POST'])]
    public function select(Request $request, ClassContext $context, SchoolClassRepository $classes): Response
    {
        $schoolClass = $classes->find($request->request->getInt('class'));
        if (null === $schoolClass || !$this->isCsrfTokenValid('class_select', (string) $request->request->get('_csrf_token')) || !$context->select($schoolClass)) {
            throw new NotFoundHttpException();
        }
        $this->addFlash('success', sprintf('Tu regardes maintenant %s.', $schoolClass->getLabel()));

        // Back to the page the menu was used on, when it is a page of this site.
        $back = (string) $request->request->get('back');

        return str_starts_with($back, '/') && !str_starts_with($back, '//') ? $this->redirect($back) : $this->redirectToRoute('app_dashboard');
    }

    #[Route('/no-class', name: 'app_no_class', methods: ['GET'])]
    public function noClass(ClassContext $context): Response
    {
        if (null !== $context->current()) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('class/no_class.html.twig');
    }
}
