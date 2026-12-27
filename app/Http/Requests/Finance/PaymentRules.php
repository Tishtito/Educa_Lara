<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\Domain\Finance\Ledger\Money;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Rules shared by recording a payment, identifying one and allocating one. */
final class PaymentRules
{
    /** At most what DECIMAL(12,2) holds. The pattern also keeps "1e3" and ".5" away from Money::cents(). */
    public static function amount(): array
    {
        return ['bail', 'required', 'numeric', 'regex:/^\d{1,10}(\.\d{1,2})?$/', 'gt:0'];
    }

    /** @return array<string, mixed> */
    public static function splits(int $schoolId, bool $required): array
    {
        return [
            'splits' => [$required ? 'required' : 'nullable', 'array', 'list', 'max:500'],
            'splits.*' => ['array'],
            'splits.*.student_id' => ['bail', 'required', 'integer', 'distinct', Rule::exists('students', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'splits.*.amount' => self::amount(),
            'splits.*.allocations' => ['nullable', 'array', 'list', 'max:200'],
            'splits.*.allocations.*.line_id' => ['bail', 'required', 'integer', 'distinct', Rule::exists('fee_document_lines', 'id')->where('school_id', $schoolId)],
            'splits.*.allocations.*.amount' => self::amount(),
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        $amount = 'Give an amount above 0 with at most two decimal places.';

        return [
            'amount.regex' => $amount,
            '*.*.amount.regex' => $amount,
            '*.*.allocations.*.amount.regex' => $amount,
            'splits.*.student_id.distinct' => 'Each pupil can be listed once per payment.',
            'received_on.before_or_equal' => 'The date received cannot be in the future.',
        ];
    }

    /** No pupil's allocations may come to more than their share. */
    public static function sharesAddUp(Validator $validator, array $splits): void
    {
        foreach ($splits as $i => $split) {
            if (self::sum($split['allocations'] ?? []) > Money::cents($split['amount'])) {
                $validator->errors()->add("splits.{$i}.allocations", 'The charges chosen come to more than this pupil\'s share.');
            }
        }
    }

    /** @param  array<int, array<string, mixed>>|null  $rows */
    public static function sum(?array $rows): int
    {
        return (int) array_sum(array_map(fn (array $r) => Money::cents($r['amount']), $rows ?? []));
    }
}
