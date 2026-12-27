<?php

declare(strict_types=1);

namespace App\Domain\Finance\Printing;

use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Reports\StatementService;
use App\Domain\People\Models\StudentEnrolment;

/** Statements as PDF: one pupil's, one family's, or a class's as a print batch. */
class StatementPrint implements PrintSource
{
    public function __construct(
        private readonly StatementService $statements,
        private readonly FeePrinter $printer,
    ) {}

    /** @param  array{academic_year_id: int, term_id?: ?int, class_id: int}  $params */
    public function render(array $params): array
    {
        $period = $this->statements->period((int) $params['academic_year_id'], isset($params['term_id']) ? (int) $params['term_id'] : null);
        $students = StudentEnrolment::query()
            ->where('academic_year_id', $period['academic_year_id'])->where('class_id', (int) $params['class_id'])
            ->pluck('student_id')->all();

        // A pupil never billed has nothing to read.
        $pages = array_values(array_filter(
            $this->statements->forStudents($students, $period),
            fn (array $s) => $s['entries'] !== [] || $s['opening'] !== 0.0,
        ));

        return $pages === [] ? ['pdf' => '', 'count' => 0] : ['pdf' => $this->pdf($pages), 'count' => count($pages)];
    }

    public function student(int $studentId, array $period): string
    {
        return $this->pdf([$this->statements->forStudent($studentId, $period)]);
    }

    public function guardian(Guardian $guardian, array $period): string
    {
        return $this->pdf([$this->statements->forGuardian($guardian, $period)]);
    }

    /** @param  list<array<string, mixed>>  $statements */
    private function pdf(array $statements): string
    {
        return $this->printer->pdf('statement', array_map(fn (array $s) => ['title' => 'Fee statement'] + $s, $statements));
    }
}
