<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeAwardApplication;
use App\Domain\Finance\Models\FeePaymentSplit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Puts a sponsor's money against what they promised pupils: LedgerAllocator's
 * counterpart for award applications. The family's own balance does not change.
 *
 * Allocate only with the applications' pupils locked (AccountLocks). Releasing
 * needs only the payment's lock: it can never overpay anything.
 */
class SponsorAllocator
{
    /**
     * Pupils to lock before allocating: those of the chosen applications, or of
     * all the sponsor's when none are chosen. Ask before the transaction starts.
     *
     * @param  list<int>  $applicationIds
     * @return list<int>
     */
    public function pupils(int $sponsorId, array $applicationIds = []): array
    {
        return $this->active($sponsorId)
            ->when($applicationIds !== [], fn (Builder $q) => $q->whereKey($applicationIds))
            ->distinct()->pluck('student_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * What the sponsor still owes, oldest first.
     *
     * @param  list<int>|null  $studentIds  only these pupils
     * @return Collection<int, object{application: FeeAwardApplication, owed: int}> keyed by application id
     */
    public function owed(int $sponsorId, ?array $studentIds = null): Collection
    {
        $applications = $this->active($sponsorId)
            ->when($studentIds !== null, fn (Builder $q) => $q->whereIn('student_id', $studentIds))
            ->orderBy('applied_on')->orderBy('id')->get();
        $paid = FeeAllocation::query()->whereIn('fee_award_application_id', $applications->modelKeys())->whereNull('reversed_on')
            ->groupBy('fee_award_application_id')->selectRaw('fee_award_application_id, SUM(amount) as total')->pluck('total', 'fee_award_application_id');

        return $applications
            ->mapWithKeys(fn (FeeAwardApplication $a) => [$a->id => (object) [
                'application' => $a,
                'owed' => Money::cents($a->amount) - Money::cents((string) ($paid[$a->id] ?? '')),
            ]])
            ->filter(fn (object $row) => $row->owed > 0);
    }

    /**
     * Pays the chosen applications, or the oldest when none are chosen. What is
     * left stays on the split, held for the sponsor.
     *
     * @param  list<array{application_id: int, amount: int|float|string}>  $chosen
     * @param  list<int>  $lockedPupils
     */
    public function pay(FeePaymentSplit $split, array $chosen, array $lockedPupils, ?int $userId): void
    {
        $owed = $this->owed((int) $split->fee_sponsor_id, $lockedPupils);
        $free = $this->held($split);

        if ($chosen === []) {
            foreach ($owed as $row) {
                $use = min($free, $row->owed);
                if ($use <= 0) {
                    break;
                }
                $this->write($split, $row->application, $use, $userId);
                $free -= $use;
            }

            return;
        }

        foreach ($chosen as $choice) {
            $cents = Money::cents($choice['amount']);
            $row = $owed->get((int) $choice['application_id']);

            if ($row === null || $cents > $row->owed) {
                throw new FinanceRuleViolation('Only '.Money::format($row->owed ?? 0).' is still owed by the sponsor on one of the awards chosen.');
            }
            if ($cents > $free) {
                throw new FinanceRuleViolation('Only '.Money::format($free).' of this payment is free to allocate.');
            }

            $this->write($split, $row->application, $cents, $userId);
            $row->owed -= $cents;
            $free -= $cents;
        }
    }

    /** What of a split is not yet used, in cents. */
    public function held(FeePaymentSplit $split): int
    {
        return Money::cents($split->amount)
            - Money::cents((string) FeeAllocation::query()->where('fee_payment_split_id', $split->id)->whereNull('reversed_on')->sum('amount'));
    }

    /** The sponsor's splits with money not yet put to an award, oldest first. @return Collection<int, object{split: FeePaymentSplit, free: int}> */
    public function heldSplits(int $sponsorId): Collection
    {
        return FeePaymentSplit::query()->where('fee_sponsor_id', $sponsorId)->whereNull('reversed_on')
            ->withSum(['allocations as used' => fn ($q) => $q->whereNull('reversed_on')], 'amount')
            ->orderBy('split_on')->orderBy('id')->get()
            ->map(fn (FeePaymentSplit $s) => (object) ['split' => $s, 'free' => Money::cents($s->amount) - Money::cents((string) $s->getAttribute('used'))])
            ->filter(fn (object $s) => $s->free > 0)->values();
    }

    /** Undoes the split's active allocations to applications. */
    public function release(FeePaymentSplit $split): void
    {
        $today = SchoolDate::today();

        FeeAllocation::query()->where('fee_payment_split_id', $split->id)->whereNotNull('fee_award_application_id')->whereNull('reversed_on')->get()
            ->each(fn (FeeAllocation $a) => $a->forceFill(['reversed_on' => max($today, $a->allocated_on->toDateString())])->save());
    }

    private function write(FeePaymentSplit $split, FeeAwardApplication $application, int $cents, ?int $userId): void
    {
        // Same dating as LedgerAllocator: not before the money, the award or an
        // earlier use of the same money that has since been undone.
        $lastFreed = FeeAllocation::query()->where('fee_payment_split_id', $split->id)->whereNotNull('reversed_on')->max('reversed_on');

        FeeAllocation::query()->create([
            'school_id' => $split->school_id,
            'fee_payment_split_id' => $split->id,
            'fee_award_application_id' => $application->id,
            'amount' => Money::decimal($cents),
            'allocated_on' => max($split->split_on->toDateString(), $application->applied_on->toDateString(), substr((string) $lastFreed, 0, 10)),
            'created_by' => $userId,
        ]);
    }

    private function active(int $sponsorId): Builder
    {
        return FeeAwardApplication::query()->where('fee_sponsor_id', $sponsorId)->whereNull('reversed_on');
    }
}
