<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Models\FeePayment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * One slip, one receipt. The key ignores case and spaces, because the same
 * M-Pesa code is typed differently at two desks, and treats M-Pesa and bank as
 * one: a payment typed in as M-Pesa turns up again on the bank's statement.
 * Cheque and receipt-book numbers are short and can meet by chance, so those
 * methods stay apart. A reversed payment gives its
 * key up, so the slip can be recorded again correctly.
 */
final class PaymentReference
{
    public static function key(PaymentMethod $method, ?string $reference): ?string
    {
        $reference = mb_strtoupper((string) preg_replace('/\s+/u', '', (string) $reference));

        $kind = in_array($method, [PaymentMethod::Mpesa, PaymentMethod::Bank], true) ? 'transfer' : $method->value;

        return $reference === '' ? null : $kind.':'.$reference;
    }

    /** @throws ValidationException when a standing payment already has this key */
    public static function refuseIfUsed(?string $key): void
    {
        $existing = $key === null ? null : FeePayment::query()->where('reference_key', $key)->first();

        if ($existing) {
            throw ValidationException::withMessages(['reference' => [self::message($existing)]]);
        }
    }

    public static function message(FeePayment $existing): string
    {
        return "This reference is already recorded on receipt {$existing->number} of {$existing->received_on->format('j M Y')}.";
    }

    /** Whether the unique index stopped a payment that another request saved a moment earlier. */
    public static function isDuplicate(UniqueConstraintViolationException $e): bool
    {
        return str_contains($e->getMessage(), 'fee_payments_reference_unique');
    }
}
