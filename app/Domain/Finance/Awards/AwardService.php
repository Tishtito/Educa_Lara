<?php

declare(strict_types=1);

namespace App\Domain\Finance\Awards;

use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Enums\AwardStatus;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeScheme;
use App\Domain\People\Models\User;
use Illuminate\Support\Facades\DB;

/** A pupil's scholarship, bursary or discount: asked for, approved or rejected, ended. */
class AwardService
{
    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly AwardApplier $applier,
        private readonly LedgerAllocator $allocator,
    ) {}

    /** @param  array<string, mixed>  $data  validated */
    public function request(int $schoolId, array $data, User $by): FeeAward
    {
        return DB::transaction(function () use ($schoolId, $data, $by): FeeAward {
            $scheme = FeeScheme::query()->lockForUpdate()->findOrFail($data['fee_scheme_id']);
            if (! $scheme->is_active) {
                throw new FinanceRuleViolation("{$scheme->name} is no longer used. Activate it first.");
            }

            $award = FeeAward::query()->create(collect($data)->except('category_ids')->all() + [
                'school_id' => $schoolId, 'status' => AwardStatus::Pending, 'created_by' => $by->id,
            ]);
            // The pivot carries school_id, like every tenant-owned table.
            $award->categories()->attach(array_fill_keys(array_unique($data['category_ids'] ?? []), ['school_id' => $schoolId]));
            $award->load(['student', 'term', 'academicYear']);

            $value = $award->value_type === 'fixed'
                ? Money::format(Money::cents($award->value)).' a term'
                : rtrim(rtrim((string) $award->value, '0'), '.').'%';
            $period = $award->term ? "{$award->term->name} {$award->academicYear->name}" : "all of {$award->academicYear->name}";

            $this->approvals->request(
                ApprovalSubject::Award, $award->id, "{$scheme->name} for {$award->student->full_name}: {$value}, {$period}", $by,
                $award->value_type === 'fixed' ? Money::cents($award->value) : null, $award->reason, $award->student_id,
            );

            return $award;
        });
    }

    /** The caller holds the approval's transaction. */
    public function approve(int $awardId, int $studentId, User $by): void
    {
        // Before reading anything: an invoice being issued now either sees this
        // award or is seen by it, never neither.
        $this->allocator->lock($studentId);
        $award = $this->pending($awardId);
        $award->forceFill(['status' => AwardStatus::Approved, 'approved_by' => $by->id, 'approved_at' => now()])->save();

        $this->applier->applyToIssued($award);
        $this->allocator->settle($studentId, $by->id);
    }

    public function reject(int $awardId): void
    {
        $this->pending($awardId)->forceFill(['status' => AwardStatus::Rejected])->save();
    }

    /** No longer used on new invoices. What it already covered stays covered. */
    public function end(FeeAward $award, string $reason): FeeAward
    {
        return DB::transaction(function () use ($award, $reason): FeeAward {
            $this->allocator->lock((int) $award->student_id);
            $award = FeeAward::query()->lockForUpdate()->findOrFail($award->id);

            if ($award->status !== AwardStatus::Approved) {
                throw new FinanceRuleViolation($award->status === AwardStatus::Pending
                    ? 'This award is still waiting for approval. Reject it instead.'
                    : "This award was already {$award->status->value}.");
            }

            $award->forceFill([
                'status' => AwardStatus::Ended,
                'ended_at' => now(),
                'reason' => mb_substr("{$award->reason}\nEnded: {$reason}", 0, 500),
            ])->save();

            return $award;
        });
    }

    private function pending(int $awardId): FeeAward
    {
        $award = FeeAward::query()->lockForUpdate()->findOrFail($awardId);

        if ($award->status !== AwardStatus::Pending) {
            throw new FinanceRuleViolation("This award was already {$award->status->value}.");
        }

        return $award;
    }
}
