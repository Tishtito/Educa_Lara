<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\Domain\Finance\Enums\PayerType;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** POST /finance/payments. */
class RecordPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;   // route carries can:record_fee_payments
    }

    public function rules(): array
    {
        $schoolId = app(TenantManager::class)->currentOrFail()->id;

        return [
            'payer_type' => ['required', Rule::enum(PayerType::class)],
            // A parent not on file can still pay: then the name is typed.
            'guardian_id' => ['nullable', 'prohibited_unless:payer_type,guardian', 'integer', Rule::exists('guardians', 'id')->where('school_id', $schoolId)],
            'fee_sponsor_id' => ['nullable', 'required_if:payer_type,sponsor', 'prohibited_unless:payer_type,sponsor', 'integer', Rule::exists('fee_sponsors', 'id')->where('school_id', $schoolId)],
            'payer_name' => ['nullable', Rule::requiredIf(fn () => $this->input('payer_type') === PayerType::Guardian->value && ! $this->filled('guardian_id')), 'string', 'max:160'],
            'payer_phone' => ['nullable', 'string', 'max:40'],
            'method' => ['required', 'string', Rule::in(array_column(PaymentMethod::recordable(), 'value'))],
            // What stops one slip being recorded twice. Cash has none.
            'reference' => ['nullable', 'required_if:method,mpesa,bank,cheque', 'string', 'max:120'],
            'client_key' => ['nullable', 'uuid'],
            'amount' => PaymentRules::amount(),
            'received_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.SchoolDate::today()],
            'notes' => ['nullable', 'string', 'max:500'],
            'sponsor_allocations' => ['nullable', 'prohibited_unless:payer_type,sponsor', 'array', 'list', 'max:500'],
            'sponsor_allocations.*.application_id' => ['bail', 'required', 'integer', 'distinct', Rule::exists('fee_award_applications', 'id')
                ->where('school_id', $schoolId)->where('fee_sponsor_id', $this->integer('fee_sponsor_id'))->whereNull('reversed_on')],
            'sponsor_allocations.*.amount' => PaymentRules::amount(),
        ] + PaymentRules::splits($schoolId, false);
    }

    public function messages(): array
    {
        return PaymentRules::messages() + [
            'sponsor_allocations.*.application_id.exists' => 'That award is not owed by this sponsor.',
            'reference.required_if' => 'Enter the M-Pesa code, bank reference or cheque number.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $left = Money::cents($this->input('amount')) - PaymentRules::sum($this->input('splits'));
            if ($left < 0) {
                $validator->errors()->add('splits', 'The pupils\' shares come to '.Money::format(-$left).' more than the payment.');
            } elseif (PaymentRules::sum($this->input('sponsor_allocations')) > $left) {
                $validator->errors()->add('sponsor_allocations', 'The awards chosen come to more than the payment.');
            }

            PaymentRules::sharesAddUp($validator, $this->input('splits') ?? []);
        }];
    }
}
