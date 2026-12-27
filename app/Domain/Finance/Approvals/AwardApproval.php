<?php

declare(strict_types=1);

namespace App\Domain\Finance\Approvals;

use App\Domain\Finance\Awards\AwardService;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\People\Models\User;

/** Approving an award also applies it to what was already invoiced in its period. */
class AwardApproval implements ApprovalHandler
{
    public function __construct(private readonly AwardService $awards) {}

    public function approve(FeeApproval $approval, User $by): void
    {
        $this->awards->approve((int) $approval->subject_id, (int) $approval->student_id, $by);
    }

    public function reject(FeeApproval $approval, User $by): void
    {
        $this->awards->reject((int) $approval->subject_id);
    }
}
