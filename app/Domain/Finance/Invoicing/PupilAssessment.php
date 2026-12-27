<?php

declare(strict_types=1);

namespace App\Domain\Finance\Invoicing;

use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\People\Models\StudentEnrolment;

/** What one pupil should be charged for a term, or why that cannot be said. */
final class PupilAssessment
{
    /** @param  list<FeeStructureItem>  $items  in ledger order: due date, then fee type */
    public function __construct(
        public readonly StudentEnrolment $enrolment,
        public readonly ?int $structureId,
        public readonly array $items,
        public readonly ?string $problem = null,
    ) {}

    public function studentId(): int
    {
        return (int) $this->enrolment->student_id;
    }

    public function total(): int
    {
        return array_sum(array_map(fn (FeeStructureItem $i) => Money::cents($i->amount), $this->items));
    }

    /** @return array{id: int, full_name: string, assessment_no: ?string, class_name: ?string} */
    public function student(): array
    {
        return StudentRefs::ref($this->enrolment->student, $this->enrolment->schoolClass?->name);
    }

    public static function describe(FeeStructureItem $item): string
    {
        return $item->description ?: (string) $item->category?->name;
    }
}
