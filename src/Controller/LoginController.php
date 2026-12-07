<?php

namespace App\Controller;

use App\Auth\EmailPolicy;
use App\Auth\LoginCodeManager;
use App\Auth\TooManyCodeRequestsException;
use App\Security\EmailCodeAuthenticator;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Step 1 of the login: the student types the school address and receives a code. */
final class LoginController extends AbstractController
{
    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(Request $request, LoginCodeManager $codes, EmailPolicy $policy, ClockInterface $clock, LoggerInterface $logger): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        $email = '';
        if ($request->isMethod('POST')) {
            $email = EmailPolicy::normalize((string) $request->request->get('email', ''));

            if (!$this->isCsrfTokenValid('login_request', (string) $request->request->get('_csrf_token'))) {
                $this->addFlash('error', 'La page a expiré, réessaie.');
            } elseif (!$policy->hasSchoolDomain($email)) {
                $this->addFlash('error', sprintf('Utilise ton adresse de l’école (…@%s).', $policy->getDomain()));
            } else {
                try {
                    $codes->requestCode($email, (string) $request->getClientIp());
                    $request->getSession()->set(EmailCodeAuthenticator::SESSION_EMAIL, $email);

                    return $this->redirectToRoute('app_login_code');
                } catch (TooManyCodeRequestsException $e) {
                    $minutes = max(1, (int) ceil(($e->retryAfter->getTimestamp() - $clock->now()->getTimestamp()) / 60));
                    $this->addFlash('error', sprintf('Trop de codes demandés. Réessaie dans %d minute%s.', $minutes, $minutes > 1 ? 's' : ''));
                } catch (TransportExceptionInterface $e) {
                    // Written to var/log/prod-*.log so the admin can see why (SMTP password, quota...).
                    $logger->error('Login code email failed: {error}', ['error' => $e->getMessage()]);
                    $this->addFlash('error', 'Le mail n’a pas pu partir. Réessaie dans quelques minutes.');
                }
            }
        }

        return $this->render('security/login.html.twig', ['email' => $email]);
    }

    /** The POST of this page is handled by EmailCodeAuthenticator. */
    #[Route('/login/code', name: 'app_login_code', methods: ['GET', 'POST'])]
    public function code(Request $request): Response
    {
        $email = (string) $request->getSession()->get(EmailCodeAuthenticator::SESSION_EMAIL, '');
        if ('' === $email) {
            return $this->redirectToRoute('app_login');
        }

        return $this->render('security/code.html.twig', ['email' => $email]);
    }

    #[Route('/logout', name: 'app_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('Handled by the firewall.');
    }
}
