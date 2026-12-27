<?php

declare(strict_types=1);

namespace App\Domain\Finance\Awards;

use App\Domain\Finance\Enums\AwardStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Ledger\LineBalance;
use App\Domain\Finance\Ledger\LineBalances;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeAwardApplication;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeSponsor;
use Illuminate\Support\Collection;

/**
 * Writes award applications. The caller has locked the pupil
 * (LedgerAllocator::lock) and settles the account afterwards.
 */
class AwardApplier
{
    public function __construct(private readonly LineBalances $balances) {}

    /**
     * Approved awards for each pupil's term, oldest first.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, Collection<int, FeeAward>> keyed by student id
     */
    public function approved(array $studentIds, int $yearId, int $termId): Collection
    {
        return FeeAward::query()->whereIn('student_id', $studentIds)
            ->where('academic_year_id', $yearId)
            ->where(fn ($q) => $q->whereNull('term_id')->orWhere('term_id', $termId))
            ->where('status', AwardStatus::Approved)
            ->with(['categories', 'scheme'])->orderBy('id')->get()->groupBy('student_id');
    }

    /** The pupil's approved awards on a newly issued invoice, or on the note that corrects one. */
    public function applyToDocument(FeeDocument $document, string $on): void
    {
        $awards = $this->approved([(int) $document->student_id], (int) $document->academic_year_id, (int) $document->term_id)->get($document->student_id);

        if ($awards === null) {
            return;
        }

        $this->apply($awards, $this->balances->forStudents([(int) $document->student_id])
            ->filter(fn (LineBalance $b) => $b->line->fee_document_id === $document->id), $on);
    }

    /** A newly approved award, on what was already invoiced in its period. */
    public function applyToIssued(FeeAward $award): void
    {
        $lines = $this->balances->forStudents([(int) $award->student_id])->filter(function (LineBalance $b) use ($award): bool {
            $document = $b->line->document;

            // Term fees: invoices, and the notes that corrected them. A debit note
            // written by hand (a breakage, a fine) is not what a bursary is for.
            return $document->academic_year_id === $award->academic_year_id
                && $document->term_id !== null
                && ($award->term_id === null || $document->term_id === $award->term_id)
                && ($document->type === DocumentType::Invoice || ($document->type === DocumentType::DebitNote && $b->line->item_key !== null));
        });

        $award->loadMissing('categories');
        foreach ($lines->groupBy(fn (LineBalance $b) => $b->line->document->term_id, preserveKeys: true) as $termLines) {
            $this->apply(collect([$award]), $termLines, SchoolDate::today());
        }
    }

    /**
     * After a credit note: no award may cover more than is still charged. When
     * the note corrects the price itself, a percentage follows the new price.
     *
     * @param  array<int, bool>  $lineIds  charge line id => whether its price was corrected
     */
    public function followCredit(int $studentId, array $lineIds): void
    {
        $balances = $this->balances->forStudents([$studentId]);
        $applications = FeeAwardApplication::query()->whereIn('fee_document_line_id', array_keys($lineIds))
            ->whereNull('reversed_on')->with('award')->orderBy('id')->get()->groupBy('fee_document_line_id');

        foreach ($applications as $lineId => $onLine) {
            $net = $balances[$lineId]->charged - $balances[$lineId]->credited;
            $left = $net;

            foreach ($onLine as $application) {
                $now = Money::cents($application->amount);
                $most = $lineIds[$lineId] && $application->award->value_type === 'percent' ? Money::percent($net, $application->award->value) : $now;
                $keep = max(0, min($now, $most, $left));
                $left -= $keep;

                if ($keep < $now) {
                    $this->reduce($application, $keep);
                }
            }
        }
    }

    /** @param  Collection<int, FeeAward>  $awards  @param  Collection<int, LineBalance>  $balances  one term's lines, in ledger order */
    private function apply(Collection $awards, Collection $balances, string $on): void
    {
        if ($balances->isEmpty()) {
            return;
        }

        $termId = $balances->first()->line->document->term_id;
        $fixedUsed = [];
        $done = [];
        $existing = FeeAwardApplication::query()->whereIn('fee_award_id', $awards->pluck('id')->all())->whereNull('reversed_on')
            ->whereHas('line.document', fn ($q) => $q->where('term_id', $termId))->get();

        foreach ($existing as $application) {
            $fixedUsed[$application->fee_award_id] = ($fixedUsed[$application->fee_award_id] ?? 0) + Money::cents($application->amount);
            $done["{$application->fee_award_id}:{$application->fee_document_line_id}"] = true;
        }

        $lines = $balances->map(fn (LineBalance $b) => [
            'category' => $b->line->category,
            'net' => $b->charged - $b->credited,
            'left' => $b->charged - $b->credited - $b->aid - $b->sponsored,
        ])->all();

        foreach (AwardCalculator::share($awards, $lines, $fixedUsed, $done) as ['award' => $award, 'line' => $lineId, 'cents' => $cents]) {
            $line = $balances[$lineId]->line;

            FeeAwardApplication::query()->create([
                'school_id' => $award->school_id,
                'fee_award_id' => $award->id,
                'fee_sponsor_id' => $award->fee_sponsor_id,
                'student_id' => $award->student_id,
                'fee_document_line_id' => $line->id,
                'amount' => Money::decimal($cents),
                'applied_on' => max($on, $line->document->issued_on->toDateString()),
            ]);
        }
    }

    /**
     * Replaces an application with a smaller one, or none. Money the sponsor had
     * already put to it moves along up to the new amount; the rest is theirs again.
     */
    private function reduce(FeeAwardApplication $application, int $cents): void
    {
        if ($application->fee_sponsor_id !== null) {
            FeeSponsor::query()->whereKey($application->fee_sponsor_id)->lockForUpdate()->first();
        }

        $on = max(SchoolDate::today(), $application->applied_on->toDateString());
        $application->forceFill(['reversed_on' => $on])->save();

        $smaller = $cents === 0 ? null : FeeAwardApplication::query()->create([
            ...$application->only(['school_id', 'fee_award_id', 'fee_sponsor_id', 'student_id', 'fee_document_line_id']),
            'amount' => Money::decimal($cents),
            'applied_on' => $on,
        ]);

        foreach (FeeAllocation::query()->where('fee_award_application_id', $application->id)->whereNull('reversed_on')->orderBy('id')->get() as $allocation) {
            $from = max($on, $allocation->allocated_on->toDateString());
            $allocation->forceFill(['reversed_on' => $from])->save();
            $moved = min($cents, Money::cents($allocation->amount));

            if ($smaller !== null && $moved > 0) {
                FeeAllocation::query()->create([
                    ...$allocation->only(['school_id', 'fee_payment_split_id', 'created_by']),
                    'fee_award_application_id' => $smaller->id,
                    'amount' => Money::decimal($moved),
                    'allocated_on' => $from,
                ]);
                $cents -= $moved;
            }
        }
    }
}
