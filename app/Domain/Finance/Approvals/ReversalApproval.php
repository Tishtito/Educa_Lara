<?php

declare(strict_types=1);

namespace App\Domain\Finance\Approvals;

use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Payments\PaymentReversals;
use App\Domain\People\Models\User;

/** Undoes the payment when its reversal is approved. */
class ReversalApproval implements ApprovalHandler
{
    public function __construct(private readonly PaymentReversals $reversals) {}

    public function approve(FeeApproval $approval, User $by): void
    {
        $this->reversals->reverse($approval->subject_id, (string) $approval->reason, $by);
    }

    public function reject(FeeApproval $approval, User $by): void
    {
        // The payment stands as it was; the approval row is the record of the request.
    }
}
