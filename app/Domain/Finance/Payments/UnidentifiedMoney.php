<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;

/** The part of a payment that nobody has been named for: what no active split covers. */
final class UnidentifiedMoney
{
    /** In cents, read now. */
    public static function of(FeePayment $payment): int
    {
        if ($payment->status !== PaymentStatus::Recorded) {
            return 0;
        }

        return Money::cents($payment->amount) - Money::cents((string) FeePaymentSplit::query()
            ->where('fee_payment_id', $payment->id)->whereNull('reversed_on')->sum('amount'));
    }
}
