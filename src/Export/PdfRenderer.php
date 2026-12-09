<?php

namespace App\Export;

use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Turns a Twig template into an A4 PDF with Dompdf (pure PHP: works on shared hosting).
 * No remote resource is ever fetched; the logo is embedded in the page.
 */
final class PdfRenderer
{
    public function __construct(
        private readonly Environment $twig,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /** @param array<string, mixed> $context */
    public function render(string $template, array $context): string
    {
        $logo = (string) file_get_contents($this->projectDir.'/public/icons/icon-192.png');
        $html = $this->twig->render($template, $context + ['logo' => 'data:image/png;base64,'.base64_encode($logo)]);

        $options = new Options();
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot($this->projectDir.'/public');
        $options->setFontCache($this->projectDir.'/var/dompdf');
        if (!is_dir($this->projectDir.'/var/dompdf')) {
            @mkdir($this->projectDir.'/var/dompdf', 0775, true);
        }

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();
        // "1 / 2" at the bottom right of every page (CSS cannot give the page count in Dompdf).
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text($canvas->get_width() - 70, $canvas->get_height() - 46, '{PAGE_NUM} / {PAGE_COUNT}', $font, 7, [0.35, 0.38, 0.42]);

        return (string) $dompdf->output();
    }

    /** @param array<string, mixed> $context */
    public function response(string $template, array $context, string $filename): Response
    {
        return new Response($this->render($template, $context), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, self::ascii($filename)),
        ]);
    }

    /** "attestation-Léa-Martin.pdf" gives "attestation-Lea-Martin.pdf" (fallback name for old browsers). */
    public static function ascii(string $name): string
    {
        return (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) iconv('UTF-8', 'ASCII//TRANSLIT', $name));
    }
}
