<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\People\Models\StudentEnrolment;

/**
 * The pupils enrolled in a year, in list order. A pupil already promoted to the
 * next year is still one of this year's; one who left is asked for on purpose,
 * for the money still to be settled with them.
 */
class ClassPupils
{
    public function __construct(private readonly StudentBriefs $briefs) {}

    /** @param  list<int>  $studentIds  @return list<int> those whose enrolment in the year has ended */
    public function left(int $academicYearId, array $studentIds): array
    {
        return StudentEnrolment::query()->where('academic_year_id', $academicYearId)->where('status', 'left')
            ->whereIn('student_id', $studentIds)->pluck('student_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return array<int, array{id: int, full_name: string, assessment_no: ?string, class_name: ?string}> keyed by pupil id, by name
     */
    public function enrolled(int $academicYearId, ?int $classId = null, bool $includeLeft = false): array
    {
        $ids = StudentEnrolment::query()
            ->where('academic_year_id', $academicYearId)
            ->when(! $includeLeft, fn ($q) => $q->where('status', '!=', 'left'))
            ->when($classId, fn ($q, int $id) => $q->where('class_id', $id))
            ->whereHas('student')
            ->pluck('student_id');

        return collect($this->briefs->for($ids, $academicYearId))->sortBy([['class_name', 'asc'], ['full_name', 'asc']])
            ->keyBy('id')->all();
    }
}
