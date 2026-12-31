<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Enums\PayerType;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Enums\RefundDestination;
use App\Domain\Finance\Enums\RefundSource;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\LineBalance;
use App\Domain\Finance\Ledger\LineBalances;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\NumberSequence;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Models\FeeRefund;
use App\Domain\People\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Giving back money the school holds but has not earned: a prepayment,
 * unidentified money, a deposit or what a sponsor overpaid; or using a deposit for the pupil's fees.
 * What is available is checked when it is asked for, less other requests
 * waiting for the same money, and again when it is approved.
 */
class Refunds
{
    public function __construct(
        private readonly AccountLocks $locks,
        private readonly ApprovalService $approvals,
        private readonly LedgerAllocator $allocator,
        private readonly LineBalances $balances,
        private readonly StudentAccounts $accounts,
        private readonly NumberSequence $numbers,
        private readonly PaymentRecorder $payments,
        private readonly SponsorAllocator $sponsors,
    ) {}

    /** @param  array<string, mixed>  $data  validated by StoreRefundRequest */
    public function request(array $data, User $by): FeeRefund
    {
        return DB::transaction(function () use ($data, $by): FeeRefund {
            $source = RefundSource::from($data['source']);
            $refund = new FeeRefund([
                'source' => $source,
                'destination' => RefundDestination::from($data['destination']),
                'student_id' => in_array($source, [RefundSource::Prepayment, RefundSource::Deposit], true) ? (int) $data['student_id'] : null,
                'fee_sponsor_id' => $source === RefundSource::Sponsor ? (int) $data['fee_sponsor_id'] : null,
                'fee_payment_id' => $source === RefundSource::Unidentified ? (int) $data['fee_payment_id'] : null,
                'fee_category_id' => $source === RefundSource::Deposit ? (int) $data['fee_category_id'] : null,
                'amount' => Money::decimal(Money::cents($data['amount'])),
                'method' => $data['method'] ?? null,
                'reference' => $data['reference'] ?? null,
                'paid_to' => $data['paid_to'] ?? null,
                'reason' => $data['reason'],
                'status' => ApprovalStatus::Pending,
                'created_by' => $by->id,
            ]);

            $payment = $this->lock($refund);
            $this->ensureAvailable($refund, $payment, countPending: true);
            $refund->save();
            $this->approvals->request(ApprovalSubject::Refund, $refund->id, $this->title($refund, $payment), $by, Money::cents($refund->amount), $refund->reason, $refund->student_id);

            return $refund;
        });
    }

    /** Runs inside ApprovalService's transaction. */
    public function approve(int $refundId, User $by): void
    {
        // A locking read, so the snapshot is not fixed before the accounts are locked.
        $refund = $this->pending($refundId);
        $payment = $this->lock($refund);
        $today = SchoolDate::today();
        $refund->number = $this->numbers->next('RF', $today);
        $transfer = $refund->destination === RefundDestination::Fees ? $this->transfer($refund, $today, $by) : null;

        if ($refund->student_id !== null) {
            // Money that a charge is waiting for is not spare.
            $this->allocator->settle($refund->student_id, $by->id);
        }
        $this->ensureAvailable($refund, $payment, countPending: false);

        $refund->fill(['status' => ApprovalStatus::Approved, 'refunded_on' => $today, 'approved_by' => $by->id, 'transfer_payment_id' => $transfer?->id])->save();

        match (true) {
            $refund->source === RefundSource::Prepayment => $this->takePrepayment($refund, $today, $by),
            $refund->source === RefundSource::Sponsor => $this->takeSponsors($refund, $today, $by),
            $refund->source === RefundSource::Unidentified => $this->take($this->payments->split($payment, Money::cents($refund->amount), $today), $refund, Money::cents($refund->amount), $today, $by),
            $transfer !== null => $this->payFees($refund, $transfer, $today, $by),
            default => null,   // A deposit paid out: depositsHeld() counts approved refunds itself.
        };
    }

    /** Runs inside ApprovalService's transaction. */
    public function reject(int $refundId): void
    {
        $this->pending($refundId)->fill(['status' => ApprovalStatus::Rejected])->save();
    }

    private function pending(int $id): FeeRefund
    {
        $refund = FeeRefund::query()->lockForUpdate()->findOrFail($id);

        if ($refund->status !== ApprovalStatus::Pending) {
            throw new FinanceRuleViolation("This refund was already {$refund->status->value}.");
        }

        return $refund;
    }

    /** The payment for unidentified money, the sponsor's payments for theirs, else the pupil. */
    private function lock(FeeRefund $refund): ?FeePayment
    {
        if ($refund->source === RefundSource::Unidentified) {
            return $this->locks->payment((int) $refund->fee_payment_id);
        }

        if ($refund->source === RefundSource::Sponsor) {
            $this->locks->paymentsOfSponsor((int) $refund->fee_sponsor_id);

            return null;
        }

        $this->locks->pupils([$refund->student_id]);

        return null;
    }

    private function ensureAvailable(FeeRefund $refund, ?FeePayment $payment, bool $countPending): void
    {
        if ($payment !== null && $payment->status !== PaymentStatus::Recorded) {
            throw new FinanceRuleViolation("Receipt {$payment->number} was reversed.");
        }

        $cents = Money::cents($refund->amount);
        $available = match ($refund->source) {
            RefundSource::Prepayment => $this->allocator->prepaid((int) $refund->student_id),
            RefundSource::Unidentified => UnidentifiedMoney::of($payment),
            RefundSource::Sponsor => (int) $this->sponsors->heldSplits((int) $refund->fee_sponsor_id)->sum('free'),
            RefundSource::Deposit => $this->accounts->depositsHeld((int) $refund->student_id)[$refund->fee_category_id] ?? 0,
        } - ($countPending ? $this->waiting($refund) : 0);

        if ($cents > $available) {
            $what = match ($refund->source) {
                RefundSource::Prepayment => 'paid in advance',
                RefundSource::Unidentified => 'unidentified on this payment',
                RefundSource::Deposit => 'held of this deposit',
                RefundSource::Sponsor => 'held for this sponsor',
            };
            throw new FinanceRuleViolation('Only '.Money::format(max(0, $available))." is {$what}".($countPending ? ' and not already waiting to be refunded.' : '.'));
        }

        if ($refund->destination === RefundDestination::Fees) {
            $owed = (int) $this->feesOwed((int) $refund->student_id)->sum(fn (LineBalance $b) => $b->outstanding()) - ($countPending ? $this->waiting($refund, fees: true) : 0);
            if ($cents > $owed) {
                throw new FinanceRuleViolation('Only '.Money::format(max(0, $owed)).' is owed in fees that this deposit can pay. Pay the rest out instead.');
            }
        }
    }

    /** Other requests waiting for the same money, or ($fees) waiting to pay the same fees. */
    private function waiting(FeeRefund $refund, bool $fees = false): int
    {
        $pending = FeeRefund::query()->where('status', ApprovalStatus::Pending)->where('student_id', $refund->student_id)->where('fee_sponsor_id', $refund->fee_sponsor_id);

        return Money::cents((string) ($fees
            ? $pending->where('destination', RefundDestination::Fees)
            : $pending->where('source', $refund->source)->where('fee_payment_id', $refund->fee_payment_id)->where('fee_category_id', $refund->fee_category_id)
        )->sum('amount'));
    }

    private function takePrepayment(FeeRefund $refund, string $today, User $by): void
    {
        $left = Money::cents($refund->amount);

        foreach ($this->allocator->freeSplits((int) $refund->student_id) as $free) {
            $use = min($left, $free->free);
            if ($use <= 0) {
                return;
            }
            $this->take($free->split, $refund, $use, $today, $by);
            $left -= $use;
        }
    }

    private function takeSponsors(FeeRefund $refund, string $today, User $by): void
    {
        $left = Money::cents($refund->amount);

        foreach ($this->sponsors->heldSplits((int) $refund->fee_sponsor_id) as $held) {
            $use = min($left, $held->free);
            if ($use <= 0) {
                return;
            }
            $this->take($held->split, $refund, $use, $today, $by);
            $left -= $use;
        }
    }

    private function take(FeePaymentSplit $split, FeeRefund $refund, int $cents, string $today, User $by): void
    {
        FeeAllocation::query()->create([
            'school_id' => $split->school_id,
            'fee_payment_split_id' => $split->id,
            'fee_refund_id' => $refund->id,
            'amount' => Money::decimal($cents),
            'allocated_on' => $today,
            'created_by' => $by->id,
        ]);
    }

    private function transfer(FeeRefund $refund, string $today, User $by): FeePayment
    {
        return $this->payments->create([
            'payer_type' => PayerType::Other->value,
            'payer_name' => 'Deposit used for fees',
            'method' => PaymentMethod::DepositTransfer->value,
            'reference' => $refund->number,
            'amount' => $refund->amount,
            'received_on' => $today,
            'notes' => $refund->reason,
        ], $by);
    }

    /**
     * Put on fees by hand, never through settle() alone: that takes the oldest
     * charge, which may be an unpaid deposit, and the money would go round in a
     * circle. The amount was limited to the fees owed, so none is left over.
     */
    private function payFees(FeeRefund $refund, FeePayment $transfer, string $today, User $by): void
    {
        $left = Money::cents($refund->amount);
        $split = $this->payments->split($transfer, $left, $today, ['student_id' => (int) $refund->student_id]);

        foreach ($this->feesOwed((int) $refund->student_id) as $balance) {
            $use = min($left, $balance->outstanding());
            if ($use <= 0) {
                break;
            }
            $this->allocator->allocate($split, $balance->line, $use, $by->id);
            $left -= $use;
        }

        $this->allocator->settle((int) $refund->student_id, $by->id);
    }

    /** Unpaid charges that are not deposits, oldest due first. @return Collection<int, LineBalance> */
    private function feesOwed(int $studentId): Collection
    {
        return $this->balances->forStudents([$studentId])->filter(fn (LineBalance $b) => ! $b->isDeposit() && $b->outstanding() > 0);
    }

    private function title(FeeRefund $refund, ?FeePayment $payment): string
    {
        return match (true) {
            $payment !== null => "Refund of unidentified money on receipt {$payment->number}",
            $refund->source === RefundSource::Sponsor => "Refund of money held for {$refund->sponsor->name}",
            $refund->source === RefundSource::Prepayment => "Refund of money paid in advance for {$refund->student->full_name}",
            $refund->destination === RefundDestination::Fees => "Use {$refund->category->name} of {$refund->student->full_name} for fees",
            default => "Refund of {$refund->category->name} to {$refund->student->full_name}",
        };
    }
}
