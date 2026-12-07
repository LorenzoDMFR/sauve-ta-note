<?php

namespace App\Planning;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Downloads the class timetable. The URL comes from PLANNING_ICS_URL (a secret).
 * "file://" URLs are accepted for local tests and demos.
 */
final class IcsFetcher
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $planningIcsUrl,
    ) {
    }

    /** Hides the secret part of the feed address in any message: "https://host/…". */
    public function redact(string $message): string
    {
        $url = trim($this->planningIcsUrl);
        if ('' === $url) {
            return $message;
        }
        $visible = preg_match('#^([a-z]+://[^/]*)#i', $url, $m) ? $m[1].'/…' : '…';

        return str_replace($url, $visible, $message);
    }

    public function fetch(): string
    {
        $url = trim($this->planningIcsUrl);
        if ('' === $url) {
            throw new \RuntimeException("L'adresse du flux ICS (PLANNING_ICS_URL) n'est pas configurée.");
        }

        if (str_starts_with($url, 'file://')) {
            $content = @file_get_contents(substr($url, 7));
            if (false === $content) {
                throw new \RuntimeException('Fichier ICS illisible : '.substr($url, 7));
            }

            return $content;
        }

        if (!str_starts_with($url, 'https://') && !str_starts_with($url, 'http://')) {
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
