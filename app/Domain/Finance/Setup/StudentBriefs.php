<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\People\Models\Student;
use App\Domain\People\Models\StudentEnrolment;

/** The {id, full_name, assessment_no, class_name} every finance response uses for a pupil. */
class StudentBriefs
{
    /**
     * @param  iterable<int>  $studentIds
     * @param  int|null  $yearId  whose class to name; the current year when null
     * @return array<int, array{id: int, full_name: string, assessment_no: ?string, class_name: ?string}>
     */
    public function for(iterable $studentIds, ?int $yearId = null): array
    {
        $ids = collect($studentIds)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $yearId ??= AcademicYear::query()->where('is_current', true)->value('id');
        $classes = StudentEnrolment::query()->with(['schoolClass' => fn ($q) => $q->withTrashed()])
            ->where('academic_year_id', $yearId)->whereIn('student_id', $ids)->get()
            ->mapWithKeys(fn (StudentEnrolment $e) => [$e->student_id => $e->schoolClass?->name]);

        return Student::query()->withTrashed()->whereKey($ids)->get()
            ->mapWithKeys(fn (Student $s) => [$s->id => [
                'id' => $s->id,
                'full_name' => $s->full_name,
                'assessment_no' => $s->assessment_no,
                'class_name' => $classes[$s->id] ?? null,
            ]])->all();
    }
}
