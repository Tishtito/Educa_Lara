<?php

declare(strict_types=1);

namespace App\Domain\Finance\Printing;

use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Invoicing\InvoiceEmails;
use App\Domain\Finance\Models\FeeInvoiceRun;
use App\Domain\Finance\Models\Guardian;

/** The family invoices of a run that email cannot reach. params: {run_id} */
class FamilyInvoicePrint implements PrintSource
{
    /** As InvoicePrint: dompdf holds the whole file in memory. */
    private const MAX_FAMILIES = 200;

    public function __construct(
        private readonly InvoiceEmails $emails,
        private readonly InvoicePages $pages,
        private readonly FeePrinter $printer,
    ) {}

    public function render(array $params): array
    {
        $run = FeeInvoiceRun::query()->findOrFail($params['run_id']);
        $ids = array_column(array_filter($this->emails->families($run)['families'], fn (array $f) => $f['status'] === 'no_email'), 'guardian_id');

        if (count($ids) > self::MAX_FAMILIES) {
            throw new FinanceRuleViolation('There are too many families for one file. Print the invoices one class at a time instead.');
        }

        $term = Term::query()->with('academicYear')->findOrFail($run->term_id);
        $pages = Guardian::query()->whereKey($ids)->orderBy('name')->orderBy('id')->get()
            ->map(fn (Guardian $g) => $this->pages->guardian($g, $term))->filter()->values()->all();

        return $pages === [] ? ['pdf' => '', 'count' => 0] : ['pdf' => $this->printer->pdf('guardian-invoice', $pages), 'count' => count($pages)];
    }
}
