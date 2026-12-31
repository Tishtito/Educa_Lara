<?php

declare(strict_types=1);

namespace App\Domain\Finance\Printing;

use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Tenancy\TenantManager;
use App\Support\PdfRenderer;

/**
 * Every finance PDF: one or many pages of one view, under the school's name and
 * logo. A page view (resources/views/finance/<view>.blade.php) prints one
 * document's body from $page and gets $school; layout.blade.php adds the
 * letterhead, stylesheet and page breaks. Text is escaped by Blade: never {!! !!}.
 */
class FeePrinter
{
    public function __construct(
        private readonly PdfRenderer $renderer,
        private readonly TenantManager $tenancy,
    ) {}

    /** @param  list<array<string, mixed>>  $pages  each is $page in the view; 'title' is printed in the letterhead */
    public function pdf(string $view, array $pages): string
    {
        $school = $this->tenancy->currentOrFail();

        return $this->renderer->render(view('finance.layout', [
            'view' => 'finance.'.$view,
            'pages' => $pages,
            'school' => $school,
            'logo' => $this->renderer->logoDataUri($school->logo_path),
            'printedOn' => SchoolDate::today(),
        ])->render());
    }
}
