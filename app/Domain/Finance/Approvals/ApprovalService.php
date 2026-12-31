<?php

declare(strict_types=1);

namespace App\Domain\Finance\Approvals;

use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\People\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * One queue for everything that needs a second look. Requesting and deciding are
 * always two recorded steps, even when one person does both, which schools
 * with a single bursar need and may do.
 */
class ApprovalService
{
    /** @var array<string, class-string<ApprovalHandler>> */
    private const HANDLERS = [
        'structure' => StructureApproval::class,
        'award' => AwardApproval::class,
        'note' => NoteApproval::class,
        'refund' => RefundApproval::class,
        'reversal' => ReversalApproval::class,
    ];

    /** $title is what the approver reads, e.g. "Refund to Jane Wanjiru". One open request per subject. */
    public function request(ApprovalSubject $type, int $subjectId, string $title, User $by, ?int $cents = null, ?string $reason = null, ?int $studentId = null): FeeApproval
    {
        if ($this->pending($type, $subjectId) !== null) {
            throw new FinanceRuleViolation('This is already waiting for approval.');
        }

        return FeeApproval::query()->create([
            'subject_type' => $type,
            'subject_id' => $subjectId,
            'student_id' => $studentId,
            'title' => mb_substr($title, 0, 255),
            'amount' => $cents === null ? null : Money::decimal($cents),
            'reason' => $reason,
            'status' => ApprovalStatus::Pending,
            'requested_by' => $by->id,
        ]);
    }

    public function pending(ApprovalSubject $type, int $subjectId): ?FeeApproval
    {
        return FeeApproval::query()->where('subject_type', $type)->where('subject_id', $subjectId)->where('status', ApprovalStatus::Pending)->first();
    }

    public function approve(FeeApproval $approval, User $by, ?string $note = null): FeeApproval
    {
        return $this->decide($approval, $by, ApprovalStatus::Approved, $note);
    }

    public function reject(FeeApproval $approval, User $by, string $note): FeeApproval
    {
        return $this->decide($approval, $by, ApprovalStatus::Rejected, $note);
    }

    private function decide(FeeApproval $approval, User $by, ApprovalStatus $decision, ?string $note): FeeApproval
    {
        return DB::transaction(function () use ($approval, $by, $decision, $note): FeeApproval {
            $fresh = FeeApproval::query()->lockForUpdate()->findOrFail($approval->id);

            if ($fresh->status !== ApprovalStatus::Pending) {
                throw new FinanceRuleViolation("This was already {$fresh->status->value}.");
            }

            $handler = app(self::HANDLERS[$fresh->subject_type->value]);
            $decision === ApprovalStatus::Approved ? $handler->approve($fresh, $by) : $handler->reject($fresh, $by);

            $fresh->fill(['status' => $decision, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note])->save();

            return $fresh;
        });
    }
}
