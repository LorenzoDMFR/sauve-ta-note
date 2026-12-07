<?php

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Sends new users to the "Premiers pas" page until they have filled it. */
final class OnboardingSubscriber implements EventSubscriberInterface
{
    private const ALLOWED_ROUTES = ['app_onboarding', 'app_logout', 'app_privacy', 'app_legal', 'app_terms'];

    public function __construct(private readonly Security $security, private readonly UrlGeneratorInterface $urls)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // After the firewall (priority 8), so the user is known.
        return [KernelEvents::REQUEST => ['onRequest', 0]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $user = $this->security->getUser();
        $route = (string) $event->getRequest()->attributes->get('_route');
        if (!$user instanceof User || $user->isOnboarded() || '' === $route || str_starts_with($route, '_') || in_array($route, self::ALLOWED_ROUTES, true)) {
            return;
        }

        $event->setResponse(new RedirectResponse($this->urls->generate('app_onboarding')));
    }
}
