<?php

declare(strict_types=1);

namespace App\Domain\Finance\Invoicing;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Enums\PayerType;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\NumberSequence;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\People\Models\Student;
use App\Domain\People\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What pupils owed, or were owed, before the school began using this module.
 * Every row is checked first and nothing is written unless all are right.
 */
class OpeningBalanceService
{
    public const MAX_ROWS = 2000;

    private const MAX_CENTS = 10_000_000_00;

    public function __construct(
        private readonly LedgerAllocator $allocator,
        private readonly NumberSequence $numbers,
        private readonly StudentRefs $students,
    ) {}

    /**
     * @param  list<array{assessment_no?: mixed, amount?: mixed}>  $rows
     * @return array{total: int, valid: int, errors: list<array{row: int, field: string, message: string}>, preview: list<array<string, mixed>>, created: int, committed: bool}
     */
    public function import(int $schoolId, AcademicYear $year, string $asOf, array $rows, bool $dryRun, User $by): array
    {
        if ($dryRun) {
            return $this->check($year, $rows)[0];
        }

        return DB::transaction(function () use ($schoolId, $year, $asOf, $rows, $by): array {
            // Before checking, in one order: the same file sent twice at once is then refused the second time.
            Student::query()->whereIn('assessment_no', $this->numbersIn($rows))->orderBy('id')->lockForUpdate()->get(['id']);
            [$result, $clean] = $this->check($year, $rows);

            if ($result['errors'] !== [] || $rows === []) {
                return $result;
            }

            $ids = array_keys($clean);
            $snapshots = $this->students->snapshots($ids, $year->id);
            // Settling is only needed where there is already something to settle with.
            $known = FeeDocument::query()->whereIn('student_id', $ids)->pluck('student_id')
                ->merge(FeePaymentSplit::query()->whereIn('student_id', $ids)->pluck('student_id'))->flip();

            foreach ($clean as $studentId => $cents) {
                if ($cents > 0) {
                    $this->owed($schoolId, $studentId, $year, $asOf, $cents, $snapshots[$studentId], $by);
                } elseif ($cents < 0) {
                    $this->credit($schoolId, $studentId, $year, $asOf, -$cents, $snapshots[$studentId], $by);
                }

                if ($known->has($studentId)) {
                    $this->allocator->settle($studentId, $by->id);
                }
            }

            return ['created' => count(array_filter($clean)), 'committed' => true] + $result;
        });
    }

    /** @return array{0: array<string, mixed>, 1: array<int, int>} the answer, and cents by student id */
    private function check(AcademicYear $year, array $rows): array
    {
        $pupils = Student::query()->whereIn('assessment_no', $this->numbersIn($rows))->get()->keyBy(fn (Student $s) => Str::lower((string) $s->assessment_no));
        $refs = $this->students->for($pupils->pluck('id'), $year->id);
        $given = $this->alreadyGiven($year, $pupils->pluck('id')->all());

        $errors = [];
        $clean = [];
        $preview = [];
        $seen = [];

        foreach (array_values($rows) as $index => $row) {
            $line = $index + 1;
            $fail = function (string $field, string $message) use (&$errors, $line): void {
                $errors[] = ['row' => $line, 'field' => $field, 'message' => $message];
            };

            $assessment = $this->text($row['assessment_no'] ?? null);
            $key = Str::lower($assessment);
            $student = $pupils->get($key);

            if ($assessment === '') {
                $fail('assessment_no', 'Assessment number is missing.');
            } elseif ($student === null) {
                $fail('assessment_no', "No pupil has assessment number {$assessment}.");
            } elseif (isset($seen[$key])) {
                $fail('assessment_no', "Assessment number {$assessment} appears twice in the file (row {$seen[$key]}).");
            } elseif (isset($given[$student->id])) {
                $fail('assessment_no', "{$student->full_name} already has an opening balance for {$year->name}. Correct it with a debit or credit note.");
            }
            $seen[$key] ??= $line;

            $cents = $this->cents($row['amount'] ?? null);
            if ($cents === null) {
                $fail('amount', 'Amount should be a number such as 12500 or -300.50.');
            } elseif (abs($cents) > self::MAX_CENTS) {
                $fail('amount', 'Amount is too large.');
            }

            if ($student !== null && $cents !== null) {
                $clean[$student->id] = $cents;
            }
            if (count($preview) < 25) {
                $preview[] = [
                    'assessment_no' => $assessment,
                    'student' => $student === null ? null : $refs[$student->id],
                    'amount' => $cents === null ? null : Money::json($cents),
                ];
            }
        }

        $invalid = count(array_unique(array_column($errors, 'row')));

        return [[
            'total' => count($rows), 'valid' => count($rows) - $invalid, 'errors' => $errors, 'preview' => $preview, 'created' => 0, 'committed' => false,
        ], $clean];
    }

    /** @param  list<int>  $studentIds  @return array<int, true> */
    private function alreadyGiven(AcademicYear $year, array $studentIds): array
    {
        $given = [];

        foreach (FeeDocument::query()->where('type', DocumentType::OpeningBalance)->where('academic_year_id', $year->id)->whereIn('student_id', $studentIds)->pluck('student_id') as $id) {
            $given[$id] = true;
        }

        $keys = array_combine(array_map(fn (int $id) => $this->creditKey($year, $id), $studentIds), $studentIds);
        foreach (FeePayment::query()->whereIn('reference_key', array_keys($keys))->pluck('reference_key') as $key) {
            $given[$keys[$key]] = true;
        }

        return $given;
    }

    private function owed(int $schoolId, int $studentId, AcademicYear $year, string $asOf, int $cents, array $snapshot, User $by): void
    {
        $document = FeeDocument::query()->create([
            ...$snapshot,
            'school_id' => $schoolId,
            'type' => DocumentType::OpeningBalance,
            'status' => DocumentStatus::Issued,
            'number' => $this->numbers->next(DocumentType::OpeningBalance->prefix(), $asOf),
            'student_id' => $studentId,
            'academic_year_id' => $year->id,
            'total' => Money::decimal($cents),
            'issued_on' => $asOf,
            'created_by' => $by->id,
            'issued_by' => $by->id,
        ]);

        FeeDocumentLine::query()->create([
            'school_id' => $schoolId,
            'fee_document_id' => $document->id,
            'student_id' => $studentId,
            'description' => 'Balance brought forward',
            'amount' => Money::decimal($cents),
            'due_on' => $asOf,
        ]);
    }

    /** Money the school already held for the pupil: a payment that is not counted as collected (PaymentMethod::Opening). */
    private function credit(int $schoolId, int $studentId, AcademicYear $year, string $asOf, int $cents, array $snapshot, User $by): void
    {
        $payment = FeePayment::query()->create([
            'school_id' => $schoolId,
            'number' => $this->numbers->next('RCT', $asOf),
            'payer_type' => $snapshot['guardian_id'] === null ? PayerType::Other : PayerType::Guardian,
            'guardian_id' => $snapshot['guardian_id'],
            'payer_name' => $snapshot['guardian_name'] ?? 'Balance brought forward',
            'method' => PaymentMethod::Opening,
            'reference' => "Balance brought forward {$year->name}",
            // Unique while it stands, so a year has one opening credit per pupil.
            'reference_key' => $this->creditKey($year, $studentId),
            'amount' => Money::decimal($cents),
            'received_on' => $asOf,
            'status' => PaymentStatus::Recorded,
            'recorded_by' => $by->id,
        ]);

        FeePaymentSplit::query()->create([
            'school_id' => $schoolId,
            'fee_payment_id' => $payment->id,
            'student_id' => $studentId,
            'amount' => Money::decimal($cents),
            'split_on' => $asOf,
        ]);
    }

    private function creditKey(AcademicYear $year, int $studentId): string
    {
        return "opening:{$year->id}:{$studentId}";
    }

    /** @return list<string> */
    private function numbersIn(array $rows): array
    {
        return array_values(array_unique(array_filter(array_map(fn (array $r) => $this->text($r['assessment_no'] ?? null), $rows), fn (string $n) => $n !== '')));
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** Null when it is not an amount. Spreadsheets give "12,500.00" as text. */
    private function cents(mixed $value): ?int
    {
        if (is_float($value)) {
            // More than two places is a mistake in the sheet, not something to round away.
            if (abs($value) > 1e12 || abs(round($value, 2) - $value) > 1e-6) {
                return null;
            }

            return Money::cents($value);
        }

        $text = str_replace([',', ' '], '', $this->text($value));

        return preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', $text) ? Money::cents($text) : null;
    }
}
