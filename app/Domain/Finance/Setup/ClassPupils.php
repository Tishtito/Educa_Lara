<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\People\Models\StudentEnrolment;

/** The pupils enrolled in a year, in list order. */
class ClassPupils
{
    public function __construct(private readonly StudentBriefs $briefs) {}

    /**
     * @return array<int, array{id: int, full_name: string, assessment_no: ?string, class_name: ?string}> keyed by pupil id, by name
     */
    public function enrolled(int $academicYearId, ?int $classId = null): array
    {
        $ids = StudentEnrolment::query()
            ->where('academic_year_id', $academicYearId)
            ->where('status', 'active')
            ->when($classId, fn ($q, int $id) => $q->where('class_id', $id))
            ->whereHas('student')
            ->pluck('student_id');

        return collect($this->briefs->for($ids, $academicYearId))->sortBy([['class_name', 'asc'], ['full_name', 'asc']])
            ->keyBy('id')->all();
    }
}
