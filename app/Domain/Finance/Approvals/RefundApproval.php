<?php

declare(strict_types=1);

namespace App\Domain\Finance\Approvals;

use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Payments\Refunds;
use App\Domain\People\Models\User;

/** Pays back the money, or uses the deposit, when a refund is approved. */
class RefundApproval implements ApprovalHandler
{
    public function __construct(private readonly Refunds $refunds) {}

    public function approve(FeeApproval $approval, User $by): void
    {
        $this->refunds->approve($approval->subject_id, $by);
    }

    public function reject(FeeApproval $approval, User $by): void
    {
        $this->refunds->reject($approval->subject_id);
    }
}
