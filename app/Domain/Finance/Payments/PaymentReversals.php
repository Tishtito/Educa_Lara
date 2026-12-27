<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\People\Models\User;
use Illuminate\Support\Facades\DB;

/** Undoing a payment recorded by mistake or bounced. The row stays; everything it paid is owed again. */
class PaymentReversals
{
    public function __construct(
        private readonly AccountLocks $locks,
        private readonly ApprovalService $approvals,
        private readonly LedgerAllocator $allocator,
        private readonly SponsorAllocator $sponsors,
        private readonly DepositGuard $deposits,
    ) {}

    public function request(FeePayment $payment, string $reason, User $by): FeeApproval
    {
        return DB::transaction(function () use ($payment, $reason, $by): FeeApproval {
            $payment = $this->locks->payment($payment->id);
            $this->ensureReversible($payment);
            $pupils = FeePaymentSplit::query()->where('fee_payment_id', $payment->id)->whereNotNull('student_id')->distinct()->pluck('student_id');

            return $this->approvals->request(
                ApprovalSubject::Reversal, $payment->id,
                'Reverse receipt '.$payment->number.($payment->payer_name ? ' from '.$payment->payer_name : ''),
                $by, Money::cents($payment->amount), $reason, $pupils->count() === 1 ? (int) $pupils->first() : null,
            );
        });
    }

    /** Runs inside ApprovalService's transaction. */
    public function reverse(int $paymentId, string $reason, User $by): void
    {
        $payment = $this->locks->payment($paymentId);
        $pupils = $this->locks->pupilsOf($payment);
        $this->ensureReversible($payment);
        $today = SchoolDate::today();

        foreach ($payment->splits()->whereNull('reversed_on')->orderBy('id')->get() as $split) {
            $split->student_id === null ? $this->sponsors->release($split) : $this->allocator->release($split);
            // Never before it was made, or a past date would count it backwards.
            $split->forceFill(['reversed_on' => max($today, $split->split_on->toDateString())])->save();
        }

        // Before settling: money that came out of the deposit must not be what makes it look paid again.
        $this->deposits->ensureCovered($pupils);

        $payment->forceFill([
            'status' => PaymentStatus::Reversed,
            'reversed_on' => $today,
            'reversal_reason' => $reason,
            'reversed_by' => $by->id,
            'reference_key' => null,
        ])->save();

        foreach ($pupils as $id) {
            $this->allocator->settle($id, $by->id);
        }
    }

    private function ensureReversible(FeePayment $payment): void
    {
        if ($payment->status !== PaymentStatus::Recorded) {
            throw new FinanceRuleViolation("Receipt {$payment->number} was already reversed.");
        }
        if ($payment->method === PaymentMethod::DepositTransfer) {
            throw new FinanceRuleViolation('This is a deposit used for fees, not money received, so it cannot be reversed.');
        }

        $refunded = FeeAllocation::query()->whereNotNull('fee_refund_id')->whereNull('reversed_on')
            ->whereIn('fee_payment_split_id', FeePaymentSplit::query()->where('fee_payment_id', $payment->id)->select('id'))->exists();
        if ($refunded) {
            throw new FinanceRuleViolation("Some of receipt {$payment->number} has been refunded, so it cannot be reversed.");
        }
    }
}
