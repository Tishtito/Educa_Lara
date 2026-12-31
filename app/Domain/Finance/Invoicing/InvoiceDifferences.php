<?php

declare(strict_types=1);

namespace App\Domain\Finance\Invoicing;

use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\People\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Invoices issued before the structure, or the pupil's profile, changed. The
 * invoice stays; the difference becomes a debit and a credit note.
 *
 * Charges are matched by item_key, which a new version of a structure keeps.
 * What was invoiced is net of issued AND pending notes, so a difference already
 * waiting for approval is not offered a second time. Credits written by hand are
 * not price corrections: a goodwill credit must never be offered back as a charge.
 */
class InvoiceDifferences
{
    public function __construct(
        private readonly FeeAssessor $assessor,
        private readonly NoteService $notes,
        private readonly LedgerAllocator $allocator,
    ) {}

    /** @param  array<int, PupilAssessment>  $assessments  @return list<array<string, mixed>> */
    public function present(Term $term, array $assessments): array
    {
        $rows = [];

        foreach ($this->find($term, $assessments) as $studentId => $difference) {
            $rows[] = [
                'student' => $assessments[$studentId]->student(),
                'document_id' => $difference['invoice']->id,
                'number' => $difference['invoice']->number,
                'invoiced' => Money::json($difference['invoiced']),
                'now' => Money::json($difference['now']),
                'changes' => array_map(fn (array $c) => [
                    'description' => $c['description'], 'from' => Money::json($c['from']), 'to' => Money::json($c['to']),
                ], $difference['changes']),
            ];
        }

        return $rows;
    }

    /**
     * Pending notes for these pupils' differences: at most one debit and one
     * credit note each.
     *
     * @param  list<int>  $studentIds
     * @return list<FeeDocument>
     */
    public function adjust(int $schoolId, Term $term, array $studentIds, string $reason, User $by): array
    {
        return DB::transaction(function () use ($schoolId, $term, $studentIds, $reason, $by): array {
            // Locked in one order, before reading: two people cannot raise the same difference.
            sort($studentIds);
            array_map($this->allocator->lock(...), $studentIds);

            $assessments = $this->assessor->assess($term, $this->assessor->pupils($term, studentIds: $studentIds));
            $notes = [];

            foreach ($this->find($term, $assessments) as $studentId => $difference) {
                [$debit, $credit] = $this->noteLines($difference['changes']);

                foreach ([[DocumentType::DebitNote, $debit], [DocumentType::CreditNote, $credit]] as [$type, $lines]) {
                    if ($lines !== []) {
                        $notes[] = $this->notes->request($schoolId, $type, $studentId, (int) $term->academic_year_id, $term->id, $difference['invoice']->id, $lines, $reason, $by);
                    }
                }
            }

            if ($notes === []) {
                throw new FinanceRuleViolation('These pupils’ invoices already match the current fees, or their notes are waiting for approval.');
            }

            return $notes;
        });
    }

    /**
     * @param  array<int, PupilAssessment>  $assessments
     * @return array<int, array{invoice: FeeDocument, invoiced: int, now: int, changes: list<array<string, mixed>>}> only pupils with a difference
     */
    private function find(Term $term, array $assessments): array
    {
        // Without one clear structure there is nothing to compare with. That a
        // pupil now has nothing to pay is an answer, though, and is compared.
        $assessments = array_filter($assessments, fn (PupilAssessment $a) => $a->structureId !== null);
        $ids = array_keys($assessments);

        $invoices = FeeDocument::query()->where('type', DocumentType::Invoice)->where('status', DocumentStatus::Issued)
            ->where('term_id', $term->id)->whereIn('student_id', $ids)->get()->keyBy('student_id');

        $charges = FeeDocumentLine::query()->whereIn('student_id', $ids)->whereNotNull('item_key')
            ->whereHas('document', fn ($q) => $q->where('term_id', $term->id)
                ->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
                ->where('status', '!=', DocumentStatus::Rejected))
            ->with('document')->orderBy('id')->get();
        $credited = $this->notes->credited($charges->modelKeys());
        $repriced = $this->notes->credited($charges->modelKeys(), priceOnly: true);

        $found = [];
        foreach ($assessments as $studentId => $assessment) {
            if (! $invoices->has($studentId)) {
                continue;
            }

            $before = [];
            foreach ($charges->where('student_id', $studentId) as $line) {
                $price = Money::cents($line->amount) - ($repriced[$line->id] ?? 0);
                $left = Money::cents($line->amount) - ($credited[$line->id] ?? 0);
                $before[$line->item_key] ??= ['cents' => 0, 'description' => $line->description, 'lines' => []];
                $before[$line->item_key]['cents'] += $price;

                // A pending debit cannot be credited yet; it is not a charge.
                if ($left > 0 && $line->document->status === DocumentStatus::Issued) {
                    $before[$line->item_key]['lines'][] = ['id' => $line->id, 'left' => $left];
                }
            }

            $changes = $this->changes($before, $assessment->items);
            if ($changes !== []) {
                $found[$studentId] = [
                    'invoice' => $invoices[$studentId],
                    'invoiced' => array_sum(array_column($before, 'cents')),
                    'now' => $assessment->total(),
                    'changes' => $changes,
                ];
            }
        }

        return $found;
    }

    /**
     * @param  array<string, array{cents: int, description: string, lines: list<array{id: int, left: int}>}>  $before  by item_key
     * @param  list<FeeStructureItem>  $items
     * @return list<array<string, mixed>>
     */
    private function changes(array $before, array $items): array
    {
        $changes = [];

        foreach ($items as $item) {
            $from = $before[$item->item_key] ?? ['cents' => 0, 'lines' => []];
            unset($before[$item->item_key]);
            $to = Money::cents($item->amount);

            if ($from['cents'] !== $to) {
                $changes[] = ['description' => PupilAssessment::describe($item), 'from' => $from['cents'], 'to' => $to, 'item' => $item, 'lines' => $from['lines']];
            }
        }

        foreach ($before as $gone) {
            if ($gone['cents'] !== 0) {
                $changes[] = ['description' => $gone['description'], 'from' => $gone['cents'], 'to' => 0, 'item' => null, 'lines' => $gone['lines']];
            }
        }

        // A lower price that hand-written credits already cover leaves nothing to credit.
        return array_values(array_filter($changes, fn (array $c) => $c['to'] > $c['from'] || $c['lines'] !== []));
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} debit lines, credit lines */
    private function noteLines(array $changes): array
    {
        $debit = [];
        $credit = [];

        foreach ($changes as $change) {
            $by = $change['to'] - $change['from'];

            if ($by > 0) {
                $debit[] = [
                    'fee_category_id' => $change['item']->fee_category_id,
                    'item_key' => $change['item']->item_key,
                    'description' => $change['description'],
                    'cents' => $by,
                    // Nobody can be late for a charge that did not exist yet.
                    'due_on' => max($change['item']->due_on->toDateString(), SchoolDate::today()),
                ];
            }

            // Newest charge first: a later debit note is undone before the invoice.
            foreach (array_reverse($change['lines']) as $line) {
                $use = min(-$by, $line['left']);
                if ($use > 0) {
                    $credit[] = ['against_line_id' => $line['id'], 'cents' => $use, 'corrects_price' => true];
                    $by += $use;
                }
            }
        }

        return [$debit, $credit];
    }
}
