<?php

declare(strict_types=1);

namespace App\Domain\Finance\Reports;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Repositories\ArrearsRepository;
use App\Domain\Finance\Repositories\StatementRepository;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Statements of account for a pupil, a class or a guardian's family, for one year or term. */
class StatementService
{
    public function __construct(private readonly TenantManager $tenancy) {}

    /**
     * The days a statement covers. A term runs until the day before the next one
     * starts, and a year likewise, so a payment made in the holidays is on
     * exactly one statement.
     *
     * @return array{academic_year_id: int, academic_year: string, term_id: ?int, term_name: ?string, from: string, to: string}
     */
    public function period(?int $academicYearId, ?int $termId): array
    {
        $term = $termId === null ? null : Term::query()->findOrFail($termId);
        $yearId = $term?->academic_year_id ?? $academicYearId;
        $year = $yearId === null
            ? AcademicYear::query()->where('is_current', true)->orderByDesc('starts_on')->first()
            : AcademicYear::query()->findOrFail($yearId);

        if ($year === null) {
            throw new FinanceRuleViolation('Choose an academic year: none is set as the current one.');
        }
        if ($year->starts_on === null || $year->ends_on === null) {
            throw new FinanceRuleViolation("Set the start and end dates of {$year->name} first.");
        }

        $from = $this->date($year->starts_on);
        $next = AcademicYear::query()->where('starts_on', '>', $from)->min('starts_on');
        $to = $next === null ? $this->date($year->ends_on) : $this->dayBefore($next);

        if ($term !== null) {
            $terms = Term::query()->where('academic_year_id', $year->id)->orderBy('term_number')->get();
            $after = $terms->first(fn (Term $t) => $t->term_number > $term->term_number);

            if (($term->starts_on === null && $term->isNot($terms->first())) || ($after !== null && $after->starts_on === null)) {
                throw new FinanceRuleViolation("Set the dates of the terms of {$year->name} first.");
            }

            // The first term takes in the days before it opened.
            $from = $term->is($terms->first()) ? $from : $this->date($term->starts_on);
            $to = $after === null ? $to : $this->dayBefore($after->starts_on);
        }

        return ['academic_year_id' => $year->id, 'academic_year' => $year->name, 'term_id' => $term?->id, 'term_name' => $term?->name, 'from' => $from, 'to' => $to];
    }

    /** One pupil's statement. @return array<string, mixed> */
    public function forStudent(int $studentId, array $period): array
    {
        return $this->forStudents([$studentId], $period)[0];
    }

    /**
     * One statement each, in name order.
     *
     * @param  list<int>  $studentIds
     * @return list<array<string, mixed>>
     */
    public function forStudents(array $studentIds, array $period): array
    {
        $entries = $this->statements()->entries($studentIds, $period['to'])->groupBy('student_id');

        return $this->people()->pupils($studentIds)->map(fn (object $pupil, int $id) => [
            'student' => $this->pupil($pupil),
            'period' => $period,
            ...$this->running($entries->get($id, collect()), $period),
        ])->values()->all();
    }

    /** One statement over every pupil billed to the guardian. @return array<string, mixed> */
    public function forGuardian(Guardian $guardian, array $period): array
    {
        $pupils = $this->people()->pupils(guardianIds: [$guardian->id]);
        $entries = $this->statements()->entries($pupils->keys()->all(), $period['to']);

        if ($pupils->count() > 1) {
            $entries = $entries->map(fn (array $e) => ['description' => $pupils[$e['student_id']]->full_name.': '.$e['description']] + $e);
        }

        return [
            'guardian' => ['id' => $guardian->id, 'name' => $guardian->name, 'phone' => $guardian->phone, 'email' => $guardian->email],
            'students' => $pupils->map($this->pupil(...))->values()->all(),
            'period' => $period,
            ...$this->running($entries, $period),
        ];
    }

    /** @return array{opening: float, entries: list<array<string, mixed>>, closing: float} */
    private function running(Collection $entries, array $period): array
    {
        [$before, $within] = $entries->partition(fn (array $e) => $e['date'] < $period['from']);
        $balance = $opening = (int) $before->sum('debit') - (int) $before->sum('credit');
        $rows = [];

        foreach ($within as $entry) {
            $balance += $entry['debit'] - $entry['credit'];
            $rows[] = [
                'date' => $entry['date'], 'type' => $entry['type'], 'reference' => $entry['reference'], 'description' => $entry['description'],
                'debit' => Money::json($entry['debit']), 'credit' => Money::json($entry['credit']), 'balance' => Money::json($balance),
            ];
        }

        return ['opening' => Money::json($opening), 'entries' => $rows, 'closing' => Money::json($balance)];
    }

    /** @return array{id: int, full_name: string, assessment_no: ?string, class_name: ?string} */
    private function pupil(object $pupil): array
    {
        return ['id' => (int) $pupil->id, 'full_name' => $pupil->full_name, 'assessment_no' => $pupil->assessment_no, 'class_name' => $pupil->class_name];
    }

    private function date(mixed $date): string
    {
        return Carbon::parse($date)->toDateString();
    }

    private function dayBefore(mixed $date): string
    {
        return Carbon::parse($date)->subDay()->toDateString();
    }

    private function statements(): StatementRepository
    {
        return new StatementRepository($this->tenancy->currentOrFail()->id);
    }

    private function people(): ArrearsRepository
    {
        return new ArrearsRepository($this->tenancy->currentOrFail()->id);
    }
}
