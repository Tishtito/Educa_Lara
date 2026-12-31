<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;

/**
 * The one lock order for money: the payment row, then pupils by ascending id,
 * then document numbers. Two requests taking them in different orders would
 * deadlock, and a request taking none could spend one payment twice.
 *
 * Take every lock before the first ordinary read of the transaction. Under
 * REPEATABLE READ that read fixes what the whole transaction sees, so reading
 * first and then waiting for a lock would act on balances from before the wait.
 */
class AccountLocks
{
    public function __construct(private readonly LedgerAllocator $allocator) {}

    public function payment(int $id): FeePayment
    {
        return FeePayment::query()->lockForUpdate()->findOrFail($id);
    }

    /** Every payment holding a sponsor's money, by ascending id, so it is not spent while it is given back. */
    public function paymentsOfSponsor(int $sponsorId): void
    {
        FeePayment::query()
            ->whereIn('id', FeePaymentSplit::query()->where('fee_sponsor_id', $sponsorId)->whereNull('reversed_on')->select('fee_payment_id'))
            ->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * @param  iterable<int|string|null>  $studentIds
     * @return list<int> the pupils locked, each once
     */
    public function pupils(iterable $studentIds): array
    {
        $ids = collect($studentIds)->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        foreach ($ids as $id) {
            $this->allocator->lock($id);
        }

        return $ids;
    }

    /** Locks every pupil a locked payment was shared with. @return list<int> */
    public function pupilsOf(FeePayment $payment): array
    {
        // A shared lock: it reads the latest rows without fixing the snapshot, and
        // does not block another pupil's settle() from adding an allocation.
        return $this->pupils(FeePaymentSplit::query()->where('fee_payment_id', $payment->id)->sharedLock()->pluck('student_id'));
    }
}
