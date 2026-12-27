<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Finance\Enums\Residence;
use App\Domain\Finance\Models\StudentFeeProfile;

/**
 * Day or boarding, and category, of pupils in a year. A pupil with nothing set
 * for the year keeps what they had in the latest earlier one: a boarder does not
 * become a day pupil, and is not billed as one, because the year turned. Nothing
 * in any year means day, no category.
 */
class StudentProfiles
{
    /**
     * @param  list<int>  $studentIds
     * @return array<int, object{residence: Residence, category_id: ?int, is_set: bool, inherited_from: ?string}> one for every pupil asked for
     */
    public function for(int $academicYearId, array $studentIds): array
    {
        // Years without dates sort by name ("2026"), which is how schools name them.
        $years = AcademicYear::query()->get()->sortBy(fn (AcademicYear $y) => [$y->starts_on?->toDateString() ?? $y->name, $y->id])->values();
        $upTo = $years->takeUntil(fn (AcademicYear $y) => $y->id === $academicYearId)->push($years->firstWhere('id', $academicYearId))->filter();
        $order = $upTo->pluck('id')->flip();

        $latest = StudentFeeProfile::query()->whereIn('academic_year_id', $order->keys())->whereIn('student_id', $studentIds)->get()
            ->sortBy(fn (StudentFeeProfile $p) => $order[$p->academic_year_id])
            ->keyBy('student_id');   // the last one wins

        $profiles = [];
        foreach ($studentIds as $id) {
            $profile = $latest->get($id);
            $isSet = $profile?->academic_year_id === $academicYearId;
            $profiles[$id] = (object) [
                'residence' => $profile?->residence ?? Residence::Day,
                'category_id' => $profile?->fee_student_category_id,
                'is_set' => $isSet,
                'inherited_from' => $profile === null || $isSet ? null : $years->firstWhere('id', $profile->academic_year_id)?->name,
            ];
        }

        return $profiles;
    }
}
