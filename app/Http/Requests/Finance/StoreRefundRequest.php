<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\RefundDestination;
use App\Domain\Finance\Enums\RefundSource;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /finance/refunds. */
class StoreRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;   // route carries can:record_fee_payments
    }

    public function rules(): array
    {
        $schoolId = app(TenantManager::class)->currentOrFail()->id;

        return [
            'source' => ['required', Rule::enum(RefundSource::class)],
            // Only a deposit can be moved to fees: a prepayment pays them by itself.
            'destination' => ['required', Rule::enum(RefundDestination::class), Rule::when($this->input('source') !== RefundSource::Deposit->value, [Rule::in([RefundDestination::PaidOut->value])])],
            'student_id' => ['nullable', 'required_if:source,prepayment,deposit', 'integer', Rule::exists('students', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'fee_sponsor_id' => ['nullable', 'required_if:source,sponsor', 'integer', Rule::exists('fee_sponsors', 'id')->where('school_id', $schoolId)],
            'fee_payment_id' => ['nullable', 'required_if:source,unidentified', 'integer', Rule::exists('fee_payments', 'id')->where('school_id', $schoolId)],
            'fee_category_id' => ['nullable', 'required_if:source,deposit', 'integer', Rule::exists('fee_categories', 'id')->where('school_id', $schoolId)->where('kind', FeeKind::RefundableDeposit->value)],
            'amount' => PaymentRules::amount(),
            'method' => ['nullable', 'string', Rule::in(array_column(PaymentMethod::recordable(), 'value'))],
            'reference' => ['nullable', 'string', 'max:120'],
            'paid_to' => ['nullable', 'string', 'max:160'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return PaymentRules::messages() + ['destination.in' => 'Only a deposit can be used for fees.'];
    }
}
