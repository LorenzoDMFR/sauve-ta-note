<?php

namespace App\Security;

use App\Auth\EmailPolicy;
use App\Auth\LoginCodeManager;
use App\Entity\User;
use App\Repository\AllowedEmailRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Step 2 of the login: checks the 6-digit code typed by the student.
 * Step 1 (sending the code) is in LoginController.
 * A first login creates the account, only after the code is correct.
 */
final class EmailCodeAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    use TargetPathTrait;

    public const SESSION_EMAIL = 'login_email';

    public function __construct(
        private readonly LoginCodeManager $codes,
        private readonly EmailPolicy $policy,
        private readonly UserRepository $users,
        private readonly AllowedEmailRepository $allowedEmails,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        // Without an address in the session there is nothing to check: LoginController sends back to /login.
        return 'app_login_code' === $request->attributes->get('_route')
            && $request->isMethod('POST')
            && $request->hasSession()
            && '' !== (string) $request->getSession()->get(self::SESSION_EMAIL, '');
    }

    public function authenticate(Request $request): Passport
    {
        $email = (string) $request->getSession()->get(self::SESSION_EMAIL, '');
        if ('' === $email) {
            throw new CustomUserMessageAuthenticationException('Ta session a expiré : redemande un code.');
        }

        return new Passport(
            new UserBadge($email, function (string $identifier): User {
                $user = $this->users->findOneByEmail($identifier);
                if (null !== $user) {
                    return $user;
                }
                if (!$this->policy->isAllowed($identifier)) {
                    throw new UserNotFoundException();
                }

                return new User($identifier); // saved only if the code is right
            }),
            new CustomCredentials(
                fn (string $code, User $user): bool => $this->codes->verify($user->getEmail(), $code),
                (string) $request->request->get('code', ''),
            ),
            [
                new CsrfTokenBadge('login_code', (string) $request->request->get('_csrf_token', '')),
                (new RememberMeBadge())->enable(),
            ],
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $user = $token->getUser();
        if ($user instanceof User) {
            // The class list decides the class: a student moved to a new class (new school year) follows it.
            $listed = $this->allowedEmails->findOneByEmail($user->getEmail());
            if (null !== $listed && $listed->getSchoolClass() !== $user->getSchoolClass()) {
                $user->moveToClass($listed->getSchoolClass());
            }
            if (null === $user->getId()) {
                $this->em->persist($user);
            }
            $this->em->flush();
        }
        $request->getSession()->remove(self::SESSION_EMAIL);

        if ($user instanceof User && !$user->isOnboarded()) {
            return new RedirectResponse($this->urls->generate('app_onboarding'));
        }

        $target = $this->getTargetPath($request->getSession(), $firewallName);

        return new RedirectResponse($target ?: $this->urls->generate('app_dashboard'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $session = $request->getSession();
        $message = match (true) {
            $exception instanceof TooManyLoginAttemptsAuthenticationException => 'Trop d’essais. Attends quelques minutes avant de réessayer.',
            $exception instanceof CustomUserMessageAuthenticationException,
            $exception instanceof CustomUserMessageAccountStatusException => $exception->getMessageKey(),
            default => 'Code incorrect ou expiré. Vérifie le dernier mail reçu, ou redemande un code.',
        };
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $message);
        }

        $route = '' === (string) $session->get(self::SESSION_EMAIL, '') ? 'app_login' : 'app_login_code';

        return new RedirectResponse($this->urls->generate($route));
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new RedirectResponse($this->urls->generate('app_login'));
    }
}
