<?php

declare(strict_types=1);

namespace App\Domain\Finance\Printing;

use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeeDocument;

/** A term's invoices, for one class or the whole school. params: {term_id, class_id?} */
class InvoicePrint implements PrintSource
{
    /** dompdf holds the whole file in memory (about 1 MB a page); more than this belongs in one file per class. */
    private const MAX_INVOICES = 200;

    public function __construct(
        private readonly InvoicePages $pages,
        private readonly FeePrinter $printer,
    ) {}

    public function render(array $params): array
    {
        $query = FeeDocument::query()->where('type', DocumentType::Invoice)->where('status', DocumentStatus::Issued)
            ->where('term_id', $params['term_id'])
            ->when($params['class_id'] ?? null, fn ($q, $id) => $q->where('class_id', $id));

        if ((clone $query)->count() > self::MAX_INVOICES) {
            throw new FinanceRuleViolation('There are too many invoices for one file. Print them one class at a time.');
        }

        $documents = $query->with('student')->get()->sortBy(fn (FeeDocument $d) => [$d->class_name, $d->student->full_name, $d->id])->values();

        return $documents->isEmpty()
            ? ['pdf' => '', 'count' => 0]
            : ['pdf' => $this->printer->pdf('invoice', $this->pages->documents($documents)), 'count' => $documents->count()];
    }
}
