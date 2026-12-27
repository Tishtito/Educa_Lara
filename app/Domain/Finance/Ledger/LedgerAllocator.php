<?php

declare(strict_types=1);

namespace App\Domain\Finance\Ledger;

use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\People\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Puts pupils' money against their charges. The only class that writes
 * allocations to charges.
 *
 * Call settle() after ANYTHING that changes what a pupil owes or has paid: an
 * invoice, a note, an award, a payment, a reversal, a refund. Every method
 * locks the pupil first, so two people at two desks cannot spend one payment twice.
 *
 * Allocations are never deleted: undoing one sets reversed_on, and it counts for
 * the days allocated_on <= day < reversed_on.
 */
class LedgerAllocator
{
    public function __construct(private readonly LineBalances $balances) {}

    /**
     * 1. Frees money from charges now covered twice (a credit note or an award
     *    after they were paid). 2. Puts free money on what is outstanding: oldest
     *    due date first, then fee type order. What is left is a prepayment.
     */
    public function settle(int $studentId, ?int $userId = null): void
    {
        DB::transaction(function () use ($studentId, $userId): void {
            $this->lock($studentId);

            foreach ($this->balances->forStudents([$studentId]) as $balance) {
                if ($balance->outstanding() < 0) {
                    $this->free($balance->line->id, -$balance->outstanding(), $userId);
                }
            }

            $free = $this->freeSplits($studentId);

            foreach ($this->balances->forStudents([$studentId]) as $balance) {
                $owed = $balance->outstanding();

                foreach ($free as $split) {
                    if ($owed <= 0) {
                        break;
                    }

                    // A deposit used for fees must not quietly become a deposit
                    // again, e.g. after a credit note frees it. It waits as a prepayment.
                    if ($balance->isDeposit() && $split->split->payment->method === PaymentMethod::DepositTransfer) {
                        continue;
                    }

                    $use = min($owed, $split->free);
                    if ($use > 0) {
                        $this->write($split->split, $balance->line, $use, $userId);
                        $split->free -= $use;
                        $owed -= $use;
                    }
                }
            }
        });
    }

    /**
     * Puts part of one split on one charge, by hand.
     *
     * @throws FinanceRuleViolation when the split or the charge has less than that left
     */
    public function allocate(FeePaymentSplit $split, FeeDocumentLine $line, int $cents, ?int $userId = null): FeeAllocation
    {
        return DB::transaction(function () use ($split, $line, $cents, $userId): FeeAllocation {
            $this->lock((int) $split->student_id);

            if ($line->student_id !== $split->student_id) {
                throw new FinanceRuleViolation('That charge belongs to another pupil.');
            }

            $free = $this->freeSplits((int) $split->student_id)->first(fn (object $s) => $s->split->id === $split->id)?->free ?? 0;
            $owed = $this->balances->forStudents([(int) $split->student_id])->get($line->id)?->outstanding() ?? 0;

            if ($cents <= 0 || $cents > $free) {
                throw new FinanceRuleViolation('Only '.Money::format($free).' of this payment is free to allocate.');
            }
            if ($cents > $owed) {
                throw new FinanceRuleViolation('Only '.Money::format(max(0, $owed)).' is still owed on '.$line->description.'.');
            }

            return $this->write($split, $line, $cents, $userId);
        });
    }

    /** Undoes every active allocation of a split to charges, for reversing a payment or allocating it again. */
    public function release(FeePaymentSplit $split, ?string $on = null): void
    {
        DB::transaction(function () use ($split, $on): void {
            $this->lock((int) $split->student_id);

            FeeAllocation::query()
                ->where('fee_payment_split_id', $split->id)
                ->whereNotNull('fee_document_line_id')
                ->whereNull('reversed_on')
                ->get()
                ->each(fn (FeeAllocation $a) => $this->reverse($a, $on));
        });
    }

    /** What is not yet used of a pupil's money: their prepayment, in cents. */
    public function prepaid(int $studentId): int
    {
        return (int) $this->freeSplits($studentId)->sum('free');
    }

    /** Active splits of a pupil with money left on them, oldest first. @return Collection<int, object{split: FeePaymentSplit, free: int}> */
    public function freeSplits(int $studentId): Collection
    {
        return FeePaymentSplit::query()
            ->where('student_id', $studentId)
            ->whereNull('reversed_on')
            ->with('payment')
            ->withSum(['allocations as used' => fn ($q) => $q->whereNull('reversed_on')], 'amount')
            ->orderBy('split_on')->orderBy('id')
            ->get()
            ->map(fn (FeePaymentSplit $s) => (object) ['split' => $s, 'free' => Money::cents($s->amount) - Money::cents((string) $s->getAttribute('used'))])
            ->filter(fn (object $s) => $s->free > 0)
            ->values();
    }

    /** Serialises everything that touches one pupil's account. Inside a transaction only. */
    public function lock(int $studentId): void
    {
        Student::query()->withTrashed()->whereKey($studentId)->lockForUpdate()->firstOrFail();
    }

    /** Takes $cents back off a charge, newest allocation first; a part-used one is replaced by a smaller one. */
    private function free(int $lineId, int $cents, ?int $userId): void
    {
        $allocations = FeeAllocation::query()->where('fee_document_line_id', $lineId)->whereNull('reversed_on')->orderByDesc('id')->get();

        foreach ($allocations as $allocation) {
            if ($cents <= 0) {
                return;
            }

            $amount = Money::cents($allocation->amount);
            $this->reverse($allocation);

            if ($amount > $cents) {
                FeeAllocation::query()->create([
                    'school_id' => $allocation->school_id,
                    'fee_payment_split_id' => $allocation->fee_payment_split_id,
                    'fee_document_line_id' => $lineId,
                    'amount' => Money::decimal($amount - $cents),
                    'allocated_on' => $allocation->reversed_on,
                    'created_by' => $userId,
                ]);
            }

            $cents -= $amount;
        }
    }

    private function reverse(FeeAllocation $allocation, ?string $on = null): void
    {
        // Never before it was made, or a past date would count it backwards.
        $allocation->forceFill(['reversed_on' => max($on ?? SchoolDate::today(), $allocation->allocated_on->toDateString())])->save();
    }

    private function write(FeePaymentSplit $split, FeeDocumentLine $line, int $cents, ?int $userId): FeeAllocation
    {
        // From the day the money was in and the charge existed, whichever is
        // later, so a payment typed in on Friday for Monday counts from Monday.
        // Not before earlier uses of the same split ended: it would be spent twice.
        $lastFreed = FeeAllocation::query()->where('fee_payment_split_id', $split->id)->whereNotNull('reversed_on')->max('reversed_on');

        return FeeAllocation::query()->create([
            'school_id' => $split->school_id,
            'fee_payment_split_id' => $split->id,
            'fee_document_line_id' => $line->id,
            'amount' => Money::decimal($cents),
            'allocated_on' => max($split->split_on->toDateString(), $line->document->issued_on->toDateString(), substr((string) $lastFreed, 0, 10)),
            'created_by' => $userId,
        ]);
    }
}
