<?php

declare(strict_types=1);

namespace App\Domain\Finance\Invoicing;

use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Awards\AwardApplier;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\NumberSequence;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\People\Models\Student;
use App\Domain\People\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Debit and credit notes, the only way to correct what was issued. A note is
 * pending, without a number, until it is approved.
 *
 * On a credit line, item_key is set only when it corrects the price of a
 * structure item (InvoiceDifferences); awards follow those and not others.
 */
class NoteService
{
    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly LedgerAllocator $allocator,
        private readonly NumberSequence $numbers,
        private readonly StudentRefs $students,
        private readonly AwardApplier $awards,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $lines  debit: {fee_category_id, description, cents, due_on, item_key?};
     *                                             credit: {against_line_id, cents, corrects_price?}
     */
    public function request(int $schoolId, DocumentType $type, int $studentId, int $yearId, ?int $termId, ?int $relatedId, array $lines, string $reason, User $by): FeeDocument
    {
        return DB::transaction(function () use ($schoolId, $type, $studentId, $yearId, $termId, $relatedId, $lines, $reason, $by): FeeDocument {
            $this->allocator->lock($studentId);
            $student = Student::query()->findOrFail($studentId);
            $total = array_sum(array_column($lines, 'cents'));

            if ($type === DocumentType::CreditNote) {
                $lines = $this->creditLines($studentId, $lines);
            }

            $note = FeeDocument::query()->create([
                ...$this->students->snapshots([$studentId], $yearId)[$studentId],
                'school_id' => $schoolId,
                'type' => $type,
                'status' => DocumentStatus::Pending,
                'student_id' => $studentId,
                'academic_year_id' => $yearId,
                'term_id' => $termId,
                'related_document_id' => $relatedId,
                'total' => Money::decimal($total),
                'reason' => $reason,
                'created_by' => $by->id,
            ]);

            foreach ($lines as $line) {
                FeeDocumentLine::query()->create([
                    'school_id' => $schoolId,
                    'fee_document_id' => $note->id,
                    'student_id' => $studentId,
                    'fee_category_id' => $line['fee_category_id'],
                    'item_key' => $line['item_key'] ?? null,
                    'description' => $line['description'],
                    'amount' => Money::decimal($line['cents']),
                    'due_on' => $line['due_on'] ?? null,
                    'against_line_id' => $line['against_line_id'] ?? null,
                ]);
            }

            $name = $type === DocumentType::CreditNote ? 'Credit note' : 'Debit note';
            $this->approvals->request(ApprovalSubject::Note, $note->id, "{$name} for {$student->full_name}", $by, $total, $reason, $studentId);

            return $note;
        });
    }

    /** On approval, inside its transaction. */
    public function issue(int $noteId, int $studentId, User $by): void
    {
        $this->allocator->lock($studentId);
        $note = $this->pending($noteId);
        $note->load('lines');

        if ($note->type === DocumentType::CreditNote) {
            // Asked again: other notes may have been issued since this was written.
            $this->checkRoom($studentId, $note->lines->map(fn (FeeDocumentLine $l) => ['against_line_id' => $l->against_line_id, 'cents' => Money::cents($l->amount)])->all(), $note->id);
        }

        $today = SchoolDate::today();
        $note->forceFill([
            ...$this->students->snapshots([$studentId], (int) $note->academic_year_id)[$studentId],
            'status' => DocumentStatus::Issued,
            'number' => $this->numbers->next($note->type->prefix(), $today),
            'issued_on' => $today,
            'issued_by' => $by->id,
        ])->save();

        if ($note->type === DocumentType::CreditNote) {
            $this->awards->followCredit($studentId, $note->lines->groupBy('against_line_id')
                ->map(fn ($lines) => $lines->contains(fn (FeeDocumentLine $l) => $l->item_key !== null))->all());
        } elseif ($note->lines->contains(fn (FeeDocumentLine $l) => $l->item_key !== null)) {
            // It completes the term's invoice, so the pupil's awards cover it as they would have.
            $this->awards->applyToDocument($note, $today);
        }

        $this->allocator->settle($studentId, $by->id);
    }

    public function reject(int $noteId): void
    {
        $this->pending($noteId)->forceFill(['status' => DocumentStatus::Rejected])->save();
    }

    /**
     * Credit notes against each charge, issued or waiting.
     *
     * @param  list<int>  $lineIds
     * @param  bool  $priceOnly  only credits that corrected a price, not hand-written ones
     * @return array<int, int> line id => cents
     */
    public function credited(array $lineIds, ?int $exceptNoteId = null, bool $priceOnly = false): array
    {
        $credited = [];

        foreach (array_chunk($lineIds, 1000) as $ids) {
            $credited += FeeDocumentLine::query()->whereIn('against_line_id', $ids)
                ->when($priceOnly, fn ($q) => $q->whereNotNull('item_key'))
                ->whereHas('document', fn ($q) => $q->where('type', DocumentType::CreditNote)->where('status', '!=', DocumentStatus::Rejected)
                    ->when($exceptNoteId !== null, fn ($q) => $q->whereKeyNot($exceptNoteId)))
                ->groupBy('against_line_id')->selectRaw('against_line_id, SUM(amount) as total')->pluck('total', 'against_line_id')
                ->map(fn ($t) => Money::cents((string) $t))->all();
        }

        return $credited;
    }

    /** @return list<array<string, mixed>> the lines, described like the charges they reduce */
    private function creditLines(int $studentId, array $lines): array
    {
        $charges = $this->checkRoom($studentId, $lines);

        return array_map(function (array $line) use ($charges): array {
            $charge = $charges[$line['against_line_id']];

            return [
                'fee_category_id' => $charge->fee_category_id,
                'item_key' => ($line['corrects_price'] ?? false) ? $charge->item_key : null,
                'description' => $charge->description,
                'cents' => $line['cents'],
                'against_line_id' => $charge->id,
            ];
        }, $lines);
    }

    /**
     * No charge may be credited for more than it is, counting notes still waiting.
     *
     * @return array<int, FeeDocumentLine> the charges by id
     */
    private function checkRoom(int $studentId, array $lines, ?int $exceptNoteId = null): array
    {
        $ids = array_values(array_unique(array_column($lines, 'against_line_id')));
        $charges = FeeDocumentLine::query()->whereIn('id', $ids)->where('student_id', $studentId)
            ->whereHas('document', fn ($q) => $q->where('status', DocumentStatus::Issued)->whereIn('type', DocumentType::charges()))
            ->get()->keyBy('id')->all();
        $credited = $this->credited($ids, $exceptNoteId);

        foreach ($lines as $line) {
            $id = $line['against_line_id'];
            $charge = $charges[$id] ?? throw new FinanceRuleViolation('A credit note can only reduce this pupil’s own issued charges.');
            $credited[$id] = ($credited[$id] ?? 0) + $line['cents'];

            if ($credited[$id] > Money::cents($charge->amount)) {
                $left = max(0, Money::cents($charge->amount) - $credited[$id] + $line['cents']);
                throw new FinanceRuleViolation('Only '.Money::format($left)." of {$charge->description} can still be credited, counting notes that are waiting for approval.");
            }
        }

        return $charges;
    }

    private function pending(int $noteId): FeeDocument
    {
        $note = FeeDocument::query()->whereIn('type', [DocumentType::DebitNote, DocumentType::CreditNote])->lockForUpdate()->findOrFail($noteId);

        if ($note->status !== DocumentStatus::Pending) {
            throw new FinanceRuleViolation("This note was already {$note->status->value}.");
        }

        return $note;
    }
}
