<?php

declare(strict_types=1);

namespace App\Domain\Finance\Invoicing;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\People\Models\Student;
use App\Domain\People\Models\StudentEnrolment;

/** Pupils as finance shows them, and who and where they are when a document is issued. Always in bulk. */
class StudentRefs
{
    /**
     * @param  iterable<int|null>  $studentIds
     * @param  int|null  $yearId  whose class to show; the current year when null
     * @return array<int, array{id: int, full_name: string, assessment_no: ?string, class_name: ?string}>
     */
    public function for(iterable $studentIds, ?int $yearId = null): array
    {
        $ids = $this->ids($studentIds);
        if ($ids === []) {
            return [];
        }

        $yearId ??= AcademicYear::query()->where('is_current', true)->value('id');
        $classes = $yearId === null ? [] : $this->classes($ids, (int) $yearId);

        return Student::query()->withTrashed()->whereIn('id', $ids)->get()
            ->mapWithKeys(fn (Student $s) => [$s->id => self::ref($s, $classes[$s->id]['class_name'] ?? null)])->all();
    }

    /** @return array{id: int, full_name: string, assessment_no: ?string, class_name: ?string} */
    public static function ref(Student $student, ?string $className): array
    {
        return ['id' => $student->id, 'full_name' => $student->full_name, 'assessment_no' => $student->assessment_no, 'class_name' => $className];
    }

    /**
     * The columns every document copies, so a later move or a change of guardian
     * does not alter what was issued.
     *
     * @param  iterable<int>  $studentIds
     * @return array<int, array{class_id: ?int, class_name: ?string, guardian_id: ?int, guardian_name: ?string}>
     */
    public function snapshots(iterable $studentIds, int $yearId): array
    {
        $ids = $this->ids($studentIds);
        $classes = $this->classes($ids, $yearId);
        $guardians = GuardianLink::query()->whereIn('student_id', $ids)->where('is_primary', true)->with('guardian')->orderByDesc('id')->get()->keyBy('student_id');

        $snapshots = [];
        foreach ($ids as $id) {
            $guardian = $guardians->get($id)?->guardian;
            $snapshots[$id] = ($classes[$id] ?? ['class_id' => null, 'class_name' => null])
                + ['guardian_id' => $guardian?->id, 'guardian_name' => $guardian?->name];
        }

        return $snapshots;
    }

    /** @return array<int, array{class_id: int, class_name: ?string}> */
    private function classes(array $ids, int $yearId): array
    {
        return StudentEnrolment::query()->whereIn('student_id', $ids)->where('academic_year_id', $yearId)
            ->with(['schoolClass' => fn ($q) => $q->withTrashed()])->get()
            ->mapWithKeys(fn (StudentEnrolment $e) => [$e->student_id => ['class_id' => $e->class_id, 'class_name' => $e->schoolClass?->name]])->all();
    }

    /** @return list<int> */
    private function ids(iterable $ids): array
    {
        return collect($ids)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
