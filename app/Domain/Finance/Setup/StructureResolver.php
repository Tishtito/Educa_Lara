<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Academics\Models\SchoolClass;
use App\Domain\Finance\Enums\StructureStatus;
use App\Domain\Finance\Models\FeeStructure;

/** Which approved structure a class is charged from in a year: its own if it has one, else its grade's. */
class StructureResolver
{
    public function forClass(SchoolClass $class, int $academicYearId): ?FeeStructure
    {
        $approved = fn () => FeeStructure::query()
            ->where('academic_year_id', $academicYearId)
            ->where('status', StructureStatus::Approved);

        return $approved()->whereHas('targets', fn ($q) => $q->where('class_id', $class->id))->first()
            ?? $approved()->whereHas('targets', fn ($q) => $q->where('grade_id', $class->grade_id))->first();
    }
}
