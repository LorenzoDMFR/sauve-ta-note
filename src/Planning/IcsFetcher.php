<?php

namespace App\Planning;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Downloads the timetable of a class. Each class has its own feed address (a secret).
 * "file://" addresses are accepted outside production only (local tests and demos).
 */
final class IcsFetcher
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $kernelEnvironment,
    ) {
    }

    /** Hides the secret part of the feed address in any message: "https://host/…". */
    public function redact(string $message, ?string $url): string
    {
        $url = trim((string) $url);
        if ('' === $url) {
            return $message;
        }
        $visible = preg_match('#^([a-z]+://[^/]*)#i', $url, $m) ? $m[1].'/…' : '…';

        return str_replace($url, $visible, $message);
    }

    public function fetch(?string $url): string
    {
        $url = trim((string) $url);
        if ('' === $url) {
            throw new \RuntimeException("L'adresse du flux ICS de la classe n'est pas configurée.");
        }
        if (str_starts_with($url, 'file://')) {
            if ('prod' === $this->kernelEnvironment) {
                throw new \RuntimeException("L'adresse du flux ICS doit commencer par https://.");
            }
            $content = @file_get_contents(substr($url, 7));
            if (false === $content) {
                throw new \RuntimeException('Fichier ICS illisible : '.substr($url, 7));
            }

            return $content;
        }
        if (!str_starts_with($url, 'https://')) {
            throw new \RuntimeException("L'adresse du flux ICS doit commencer par https://.");
        }

        $response = $this->httpClient->request('GET', $url, [
            'timeout' => 15,
            'max_duration' => 30,
            'headers' => ['User-Agent' => 'sauvetanote-sync/1.0 (student tutoring planner)'],
        ]);

        // getContent() throws on network errors and on 3xx/4xx/5xx answers.
        return $response->getContent();
    }
}
