<?php

declare(strict_types=1);

namespace App\Domain\Finance\Ledger;

use InvalidArgumentException;

/**
 * Money as whole cents. DECIMAL columns come back as strings; add and compare
 * them here as integers, never as floats, so shares always add up.
 */
final class Money
{
    public static function cents(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        // Only ever a number that came from JSON validation: two places are exact.
        $text = is_float($amount) ? number_format($amount, 2, '.', '') : trim((string) $amount);

        if (! preg_match('/^(-?)(\d+)(?:\.(\d{1,2})0*)?$/', $text, $m)) {
            throw new InvalidArgumentException("Not an amount of money: {$text}");
        }

        $cents = ((int) $m[2]) * 100 + (int) str_pad($m[3] ?? '', 2, '0');

        return $m[1] === '-' ? -$cents : $cents;
    }

    /** For a DECIMAL column. */
    public static function decimal(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** For JSON: a plain number of shillings. */
    public static function json(int $cents): float
    {
        return $cents / 100;
    }

    /** For people: "KES 12,500" or "KES 12,500.50". */
    public static function format(int $cents): string
    {
        return ($cents < 0 ? '-' : '').'KES '.number_format(abs($cents) / 100, $cents % 100 === 0 ? 0 : 2);
    }

    /** A percentage of an amount, half a cent rounding up. $percent is a decimal string such as "12.50". */
    public static function percent(int $cents, string|int|float $percent): int
    {
        return intdiv($cents * self::cents($percent) + 5000, 10000);
    }
}
