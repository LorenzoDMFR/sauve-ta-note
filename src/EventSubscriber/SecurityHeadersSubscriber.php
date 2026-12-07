<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** A few HTTP headers that make the browser stricter (clickjacking, sniffing, referrers, stored pages). */
final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => [
            ['onResponse', 0],
            // After the session listener (priority -1000), which writes "max-age=0, must-revalidate, private".
            ['keepPagesOutOfBrowserCache', -1024],
        ]];
    }

    /**
     * Pages are never stored by the browser (Cache-Control: no-store):
     *  - after a logout on a shared computer, Back cannot show the previous student's pages again;
     *  - Firefox keeps the pages left behind in its back-forward cache, and with that cache it sometimes shows
     *    its own empty window for one frame when following a link (Mozilla bug 1740499, still open in 153 ESR):
     *    a black flash with a dark theme. A page that is not stored never enters that cache.
     */
    public function keepPagesOutOfBrowserCache(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        if ($event->isMainRequest() && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            $response->headers->addCacheControlDirective('no-store');
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $headers = $event->getResponse()->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'same-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($event->getRequest()->isSecure()) {
            // The browser will refuse plain HTTP for this site for one year.
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
    }
}
