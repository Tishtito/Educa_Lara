<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Services;

use App\Domain\Reporting\Enums\ReportTemplate;
use App\Support\PdfRenderer;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Turns report-card payloads (ReportCardBuilder) into a PDF.
 *
 * dompdf, as legacy used. Each card is printed in the template it carries
 * (ReportTemplate; resources/views/reports/templates/<template>/card.blade.php
 * with that template's print stylesheet) — a live card carries the school's
 * current choice, an issued one the template it was frozen with. The lock-down (no remote
 * loading, PHP or JavaScript) is PdfRenderer's.
 */
class ReportCardRenderer
{
    public function __construct(private readonly PdfRenderer $renderer) {}

    /** @param list<array<string, mixed>> $cards */
    public function pdf(array $cards): string
    {
        if ($cards === []) {
            throw new InvalidArgumentException('No report cards to render.');
        }

        $html = view('reports.document', [
            'cards' => array_values($cards),
            'css' => $this->stylesheets($cards),
            'logo' => $this->renderer->logoDataUri($cards[array_key_first($cards)]['school']['logo_path'] ?? null),
        ])->render();

        return $this->renderer->render($html);
    }

    /**
     * The stylesheet of each template in the document, once each, in the order
     * first used. Templates prefix their classes (rp-, rm-, rf-) so they can
     * share a document: a class batch of a published exam may hold cards issued
     * under different templates.
     *
     * @param  array<array-key, array<string, mixed>>  $cards
     */
    private function stylesheets(array $cards): string
    {
        $css = [];

        foreach ($cards as $card) {
            $template = ReportTemplate::fromCard($card);
            $css[$template->value] ??= File::get($template->stylesheetPath());
        }

        return implode("\n", $css);
    }
}
