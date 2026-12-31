<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** The type gives a document's sign: only credit notes reduce what is owed. */
enum DocumentType: string
{
    case Invoice = 'invoice';
    case DebitNote = 'debit_note';
    case CreditNote = 'credit_note';
    case OpeningBalance = 'opening_balance';

    /** Adds to what the pupil owes. */
    public function isCharge(): bool
    {
        return $this !== self::CreditNote;
    }

    /** The prefix of its number (NumberSequence). */
    public function prefix(): string
    {
        return match ($this) {
            self::Invoice => 'INV',
            self::DebitNote => 'DN',
            self::CreditNote => 'CN',
            self::OpeningBalance => 'OB',
        };
    }

    /** @return list<string> */
    public static function charges(): array
    {
        return [self::Invoice->value, self::DebitNote->value, self::OpeningBalance->value];
    }
}
