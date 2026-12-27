<?php

declare(strict_types=1);

namespace App\Support;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * HTML to PDF, locked down. Documents contain text typed by people, and a
 * renderer that fetches remote URLs from its input is a server-side request
 * forgery hole: remote loading, embedded PHP and JavaScript are off, the
 * filesystem is chrooted to the print views, and the only image, the school
 * logo, is read from the school's own storage and inlined.
 */
class PdfRenderer
{
    private const MAX_LOGO_BYTES = 2 * 1024 * 1024;

    private const LOGO_MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif'];

    public function render(string $html, string $orientation = 'portrait'): string
    {
        $dompdf = new Dompdf($this->options());
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', $orientation);
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /** The school logo as a data URI, or null if unset, missing or not a small image. */
    public function logoDataUri(?string $path): ?string
    {
        if ($path === null || $path === '' || str_contains($path, '..')) {
            return null;
        }

        $disk = Storage::disk('public');

        if (! $disk->exists($path) || $disk->size($path) > self::MAX_LOGO_BYTES) {
            return null;
        }

        $mime = $disk->mimeType($path);

        if (! in_array($mime, self::LOGO_MIME_TYPES, true)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($disk->get($path));
    }

    private function options(): Options
    {
        $work = storage_path('framework/dompdf');
        File::ensureDirectoryExists($work);

        return (new Options)
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false)
            ->setChroot([resource_path('views/reports'), resource_path('views/finance')])
            ->setDefaultFont('Helvetica')
            // dompdf's defaults write into vendor/, which the web user cannot
            // (and should not) write to in production.
            ->setTempDir($work)
            ->setFontCache($work)
            ->setFontDir($work);
    }
}
