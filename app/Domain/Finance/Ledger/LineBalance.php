<?php

declare(strict_types=1);

namespace App\Domain\Finance\Ledger;

use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Finance\Models\FeeDocumentLine;

/** One charge and what has happened to it. All amounts in cents. */
final class LineBalance
{
    public function __construct(
        public readonly FeeDocumentLine $line,
        public readonly int $charged,
        public readonly int $credited,   // credit notes against it
        public readonly int $aid,        // school-funded awards
        public readonly int $sponsored,  // moved to a sponsor's account
        public readonly int $paid,       // allocations
    ) {}

    /** What the family still owes on it. Negative only for a moment, until LedgerAllocator::settle() frees the excess. */
    public function outstanding(): int
    {
        return $this->charged - $this->credited - $this->aid - $this->sponsored - $this->paid;
    }

    public function isDeposit(): bool
    {
        return $this->line->category?->kind === FeeKind::RefundableDeposit;
    }
}
