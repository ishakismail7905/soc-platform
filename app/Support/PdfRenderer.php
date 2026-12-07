<?php

namespace App\Support;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

/**
 * HTML to PDF, locked down (Review Focus 4). Every setting that matters for safety is written out
 * here, so neither a package default nor a config file can loosen it:
 * every protocol is refused (http, https, file, data; phar and the rest are not even listed), so the
 * renderer fetches and reads nothing a document points to; PHP and JavaScript in a document are off; the chroot is the report
 * templates' own folder. Only our Blade templates are rendered, with {{ }} escaping.
 * Fonts are the DejaVu files that ship with dompdf, embedded as a subset.
 */
class PdfRenderer
{
    public function options(): Options
    {
        $fontCache = storage_path('framework/cache/pdf-fonts'); // font metrics only
        File::ensureDirectoryExists($fontCache, 0700);

        // A listed protocol with a rule that always refuses: dompdf 3.1.6 stumbles over CSS url() when the list is empty.
        $refuse = fn (string $uri): array => [false, 'Reports load no resources.'];

        return (new Options)
            ->setIsRemoteEnabled(false)
            ->setAllowedRemoteHosts([])
            ->setAllowedProtocols(array_fill_keys(['http://', 'https://', 'file://', 'data://'], ['rules' => [$refuse]]))
            ->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false)
            ->setChroot([resource_path('views/reports')])
            ->setFontCache($fontCache)
            ->setDefaultFont('DejaVu Sans')
            ->setIsFontSubsettingEnabled(true)
            ->setDefaultPaperSize('a4')
            ->setPdfBackend('CPDF');
    }

    public function render(string $html): string
    {
        $dompdf = new Dompdf($this->options());
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return $dompdf->output() ?? throw new \RuntimeException('The PDF could not be produced.');
    }
}
