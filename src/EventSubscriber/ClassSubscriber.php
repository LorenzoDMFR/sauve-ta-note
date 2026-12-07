<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\School\ClassContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Every page of the site belongs to a class. A student whose address is in no
 * class list sees a page that explains it; an admin without any class yet is
 * sent to the admin area to create one.
 */
final class ClassSubscriber implements EventSubscriberInterface
{
    private const ALLOWED_ROUTES = ['app_no_class', 'app_logout', 'app_privacy', 'app_legal', 'app_terms', 'app_profile_delete'];

    public function __construct(
        private readonly Security $security,
        private readonly ClassContext $context,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the firewall (priority 8) and before the onboarding (priority 0).
        return [KernelEvents::REQUEST => ['onRequest', 1]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $user = $this->security->getUser();
        $route = (string) $event->getRequest()->attributes->get('_route');
        if (!$user instanceof User || '' === $route || str_starts_with($route, '_') || str_starts_with($route, 'admin') || str_starts_with($route, 'app_admin') || in_array($route, self::ALLOWED_ROUTES, true)) {
            return;
        }
        if (null !== $this->context->current()) {
            return;
        }
        $target = $user->isClassAdmin() ? $this->urls->generate('admin') : $this->urls->generate('app_no_class');
        $event->setResponse(new RedirectResponse($target));
    }
}
