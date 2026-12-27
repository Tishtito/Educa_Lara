<?php

declare(strict_types=1);

namespace App\Domain\Finance\Approvals;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Finance\Enums\StructureStatus;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Models\FeeStructure;
use App\Domain\Finance\Models\FeeStructureTarget;
use App\Domain\People\Models\User;

/** Approving a structure freezes it, retires the version it replaces, and keeps one per grade or class. */
class StructureApproval implements ApprovalHandler
{
    public function approve(FeeApproval $approval, User $by): void
    {
        $structure = $this->submitted($approval);

        // One approval at a time per year, or two structures for the same grade
        // could each pass the check below.
        AcademicYear::query()->lockForUpdate()->findOrFail($structure->academic_year_id);
        $approved = FeeStructure::query()
            ->where('academic_year_id', $structure->academic_year_id)
            ->where('status', StructureStatus::Approved)
            ->lockForUpdate()->with('targets')->get();

        $this->refuseClash($structure, $approved->where('id', '!=', $structure->previous_id));

        $approved->firstWhere('id', $structure->previous_id)
            ?->fill(['status' => StructureStatus::Superseded, 'superseded_at' => now()])->save();

        $structure->fill(['status' => StructureStatus::Approved, 'approved_by' => $by->id, 'approved_at' => now()])->save();
    }

    public function reject(FeeApproval $approval, User $by): void
    {
        $this->submitted($approval)->fill(['status' => StructureStatus::Draft])->save();
    }

    private function submitted(FeeApproval $approval): FeeStructure
    {
        $structure = FeeStructure::query()->lockForUpdate()->findOrFail($approval->subject_id);

        if ($structure->status !== StructureStatus::Submitted) {
            throw new FinanceRuleViolation("This structure is {$structure->status->value}, not waiting for approval.");
        }

        return $structure;
    }

    /**
     * A class may have its own structure beside its grade's: the class's wins.
     *
     * @param  iterable<FeeStructure>  $others
     */
    private function refuseClash(FeeStructure $structure, iterable $others): void
    {
        $targets = $structure->targets()->with(['grade', 'schoolClass' => fn ($q) => $q->withTrashed()])->get();

        foreach ($others as $other) {
            $clash = $targets->first(fn (FeeStructureTarget $mine) => $other->targets->contains(
                fn (FeeStructureTarget $theirs) => $mine->grade_id === $theirs->grade_id && $mine->class_id === $theirs->class_id,
            ));

            if ($clash !== null) {
                $name = $clash->grade?->name ?? $clash->schoolClass?->name;
                throw new FinanceRuleViolation("“{$other->name}” is already approved for {$name} this year. Make a new version of it instead.");
            }
        }
    }
}
