<?php

declare(strict_types=1);

namespace App\Domain\Finance\Approvals;

use App\Domain\Finance\Models\FeeApproval;
use App\Domain\People\Models\User;

/**
 * What a decision does to its subject. Runs inside ApprovalService's
 * transaction; throw FinanceRuleViolation to refuse, and nothing is decided.
 */
interface ApprovalHandler
{
    public function approve(FeeApproval $approval, User $by): void;

    public function reject(FeeApproval $approval, User $by): void;
}
