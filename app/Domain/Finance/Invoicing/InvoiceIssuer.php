<?php

declare(strict_types=1);

namespace App\Domain\Finance\Invoicing;

use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Awards\AwardApplier;
use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\NumberSequence;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\FeeInvoiceRun;
use Illuminate\Support\Facades\DB;

/** Issues one pupil's invoice for a term, whole or not at all. */
class InvoiceIssuer
{
    public function __construct(
        private readonly LedgerAllocator $allocator,
        private readonly NumberSequence $numbers,
        private readonly StudentRefs $students,
        private readonly AwardApplier $awards,
    ) {}

    /** Null when the pupil already has an invoice for the term, which is left as it is. */
    public function issue(FeeInvoiceRun $run, Term $term, PupilAssessment $assessment): ?FeeDocument
    {
        $studentId = $assessment->studentId();

        return DB::transaction(function () use ($run, $term, $assessment, $studentId): ?FeeDocument {
            // First, so everything read below is what stands once we hold the pupil.
            $this->allocator->lock($studentId);

            $key = "{$studentId}:{$term->id}";
            if (FeeDocument::query()->where('invoice_key', $key)->exists()) {
                return null;
            }

            $issuedOn = $run->issued_on->toDateString();
            $invoice = FeeDocument::query()->create([
                ...$this->students->snapshots([$studentId], (int) $term->academic_year_id)[$studentId],
                'school_id' => $run->school_id,
                'type' => DocumentType::Invoice,
                'status' => DocumentStatus::Issued,
                'number' => $this->numbers->next(DocumentType::Invoice->prefix(), $issuedOn),
                'invoice_key' => $key,
                'student_id' => $studentId,
                'academic_year_id' => $term->academic_year_id,
                'term_id' => $term->id,
                'fee_structure_id' => $assessment->structureId,
                'fee_invoice_run_id' => $run->id,
                'total' => Money::decimal($assessment->total()),
                'issued_on' => $issuedOn,
                'created_by' => $run->requested_by,
                'issued_by' => $run->requested_by,
            ]);

            foreach ($assessment->items as $item) {
                FeeDocumentLine::query()->create([
                    'school_id' => $run->school_id,
                    'fee_document_id' => $invoice->id,
                    'student_id' => $studentId,
                    'fee_category_id' => $item->fee_category_id,
                    'item_key' => $item->item_key,
                    'description' => PupilAssessment::describe($item),
                    'amount' => $item->amount,
                    'due_on' => $item->due_on,
                ]);
            }

            $this->awards->applyToDocument($invoice, $issuedOn);
            $this->allocator->settle($studentId, $run->requested_by);

            return $invoice;
        }, 3);
    }
}
