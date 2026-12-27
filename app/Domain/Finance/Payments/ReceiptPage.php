<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;

/** One receipt as resources/views/finance/receipt.blade.php prints it. */
class ReceiptPage
{
    public function __construct(
        private readonly PaymentPresenter $presenter,
        private readonly StudentAccounts $accounts,
        private readonly SponsorAllocator $sponsors,
    ) {}

    /** @return array<string, mixed> */
    public function build(FeePayment $payment): array
    {
        $payment = $this->presenter->loaded($payment);
        $reversed = $payment->status === PaymentStatus::Reversed;

        return [
            'title' => 'Receipt',
            'payment' => $payment,
            'method' => match ($payment->method) {
                PaymentMethod::Mpesa => 'M-Pesa',
                PaymentMethod::Opening => 'Balance brought forward',
                PaymentMethod::DepositTransfer => 'Deposit used for fees',
                default => ucfirst($payment->method->value),
            },
            'reversed' => $reversed,
            'amount' => Money::format(Money::cents($payment->amount)),
            'unidentified' => $reversed ? null : $this->positive(UnidentifiedMoney::of($payment)),
            'as_of' => SchoolDate::today(),
            'shares' => $payment->splits->map(fn (FeePaymentSplit $split) => $this->share($split))->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function share(FeePaymentSplit $split): array
    {
        $student = PaymentPresenter::student($split->student);

        return [
            'name' => $student['full_name'] ?? $split->sponsor?->name ?? 'Unidentified money',
            'detail' => $student ? implode(' · ', array_filter([$student['assessment_no'], $student['class_name']])) : '',
            'amount' => Money::format(Money::cents($split->amount)),
            'lines' => $split->allocations->map(fn (FeeAllocation $a) => [
                'number' => PaymentPresenter::documentNumber($a),
                'description' => PaymentPresenter::description($a),
                'amount' => Money::format(Money::cents($a->amount)),
            ])->all(),
            'held' => $this->positive(PaymentPresenter::unused($split)),
            'balance' => $this->balance($split),
        ];
    }

    /**
     * The account now, dated on the receipt. Not as it was when the payment was
     * recorded: a receipt printed again later would show a balance nobody owes.
     */
    private function balance(FeePaymentSplit $split): ?string
    {
        if ($split->student_id !== null) {
            $cents = $this->accounts->summary($split->student_id)['balance'];

            return $cents < 0 ? Money::format(-$cents).' in credit' : Money::format($cents);
        }

        return $split->fee_sponsor_id === null ? null : Money::format((int) $this->sponsors->owed($split->fee_sponsor_id)->sum('owed'));
    }

    private function positive(int $cents): ?string
    {
        return $cents > 0 ? Money::format($cents) : null;
    }
}
