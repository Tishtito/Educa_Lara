<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\StudentAccounts;

/**
 * A deposit given back or used for fees must stay paid. Taking away the money
 * that paid it would leave the school having returned a deposit it never held.
 */
class DepositGuard
{
    public function __construct(private readonly StudentAccounts $accounts) {}

    /** @param  list<int>  $studentIds */
    public function ensureCovered(array $studentIds): void
    {
        foreach ($studentIds as $id) {
            if (min([0, ...array_values($this->accounts->depositsHeld($id))]) < 0) {
                throw new FinanceRuleViolation('This money paid a deposit that has since been refunded or used for fees, so it cannot be taken off that deposit.');
            }
        }
    }
}
