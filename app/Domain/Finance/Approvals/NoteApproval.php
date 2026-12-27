<?php

declare(strict_types=1);

namespace App\Domain\Finance\Approvals;

use App\Domain\Finance\Invoicing\NoteService;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\People\Models\User;

/** Approving a debit or credit note issues it: that is when it gets its number and starts to count. */
class NoteApproval implements ApprovalHandler
{
    public function __construct(private readonly NoteService $notes) {}

    public function approve(FeeApproval $approval, User $by): void
    {
        $this->notes->issue((int) $approval->subject_id, (int) $approval->student_id, $by);
    }

    public function reject(FeeApproval $approval, User $by): void
    {
        $this->notes->reject((int) $approval->subject_id);
    }
}
