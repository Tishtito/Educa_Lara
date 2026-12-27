<?php

declare(strict_types=1);

namespace App\Domain\Finance\Ledger;

use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeAwardApplication;
use App\Domain\Finance\Models\FeeDocumentLine;
use Illuminate\Support\Collection;

/**
 * What is owed on each issued charge, now. The one definition of "outstanding"
 * for anything that writes; ArrearsRepository answers the same question for
 * reports, for many pupils and past dates, and a test holds the two equal.
 */
class LineBalances
{
    /**
     * Every issued charge of these pupils, oldest due first, then in fee type order.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, LineBalance> keyed by line id
     */
    public function forStudents(array $studentIds): Collection
    {
        $lines = FeeDocumentLine::query()
            ->whereIn('student_id', $studentIds)
            ->whereHas('document', fn ($q) => $q->where('status', DocumentStatus::Issued)->whereIn('type', DocumentType::charges()))
            ->with(['category', 'document'])
            ->get();

        $credited = $this->sums(FeeDocumentLine::query()
            ->whereIn('student_id', $studentIds)
            ->whereNotNull('against_line_id')
            ->whereHas('document', fn ($q) => $q->where('status', DocumentStatus::Issued)->where('type', DocumentType::CreditNote)), 'against_line_id');
        $aid = $this->sums(FeeAwardApplication::query()->whereIn('student_id', $studentIds)->whereNull('reversed_on')->whereNull('fee_sponsor_id'), 'fee_document_line_id');
        $sponsored = $this->sums(FeeAwardApplication::query()->whereIn('student_id', $studentIds)->whereNull('reversed_on')->whereNotNull('fee_sponsor_id'), 'fee_document_line_id');
        $paid = $this->sums(FeeAllocation::query()->whereIn('fee_document_line_id', $lines->modelKeys())->whereNull('reversed_on'), 'fee_document_line_id');

        return $lines
            ->sortBy(fn (FeeDocumentLine $l) => [$l->due_on?->toDateString() ?? '', $l->category?->sort_order ?? -1, $l->id])
            ->mapWithKeys(fn (FeeDocumentLine $l) => [$l->id => new LineBalance(
                line: $l,
                charged: Money::cents($l->amount),
                credited: $credited[$l->id] ?? 0,
                aid: $aid[$l->id] ?? 0,
                sponsored: $sponsored[$l->id] ?? 0,
                paid: $paid[$l->id] ?? 0,
            )]);
    }

    /** @return array<int, int> key => cents */
    private function sums($query, string $key): array
    {
        return $query->groupBy($key)->selectRaw("{$key} as line_id, SUM(amount) as total")->pluck('total', 'line_id')
            ->map(fn ($total) => Money::cents((string) $total))->all();
    }
}
