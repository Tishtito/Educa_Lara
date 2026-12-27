<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Enums\PayerType;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\People\Models\Student;
use App\Domain\People\Models\User;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Payments from a bank or M-Pesa statement. Like the pupil import, every row
 * is checked first and nothing is saved unless all are good, so a statement is
 * never half recorded. A row whose pupil cannot be found is still money
 * received: it is recorded as unidentified, and the preview says so.
 */
class PaymentImport
{
    public const MAX_ROWS = 2000;

    public function __construct(
        private readonly PaymentRecorder $payments,
        private readonly AccountLocks $locks,
        private readonly LedgerAllocator $allocator,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{total: int, valid: int, errors: list<array{row: int, field: string, message: string}>, preview: list<array<string, mixed>>, unidentified: list<array<string, mixed>>, created: int, committed: bool}
     */
    public function import(PaymentMethod $method, array $rows, bool $dryRun, User $by): array
    {
        $rows = array_map(fn (array $row) => array_map($this->text(...), $row), array_values($rows));
        [$clean, $errors] = $this->check($method, $rows);

        $result = [
            'total' => count($rows),
            'valid' => count($rows) - collect($errors)->pluck('row')->unique()->count(),
            'errors' => $errors,
            'preview' => array_map($this->preview(...), array_slice($clean, 0, 25)),
            // All of them, not only those in the first 25: these need a person.
            'unidentified' => array_map($this->preview(...), array_values(array_filter($clean, fn (array $r) => $r['student'] === null))),
            'created' => 0,
            'committed' => false,
        ];

        if ($dryRun || $errors !== [] || $rows === []) {
            return $result;
        }

        try {
            DB::transaction(fn () => $this->save($method, $clean, $by));
        } catch (UniqueConstraintViolationException $e) {
            if (! PaymentReference::isDuplicate($e)) {
                throw $e;
            }

            // Somebody recorded one of these a moment ago. Checking again names the row and the receipt.
            return $this->import($method, $rows, true, $by);
        }

        return ['created' => count($clean), 'committed' => true] + $result;
    }

    /** @param  list<array<string, mixed>>  $clean */
    private function save(PaymentMethod $method, array $clean, User $by): void
    {
        $pupils = $this->locks->pupils(array_map(fn (array $r) => $r['student']?->id, $clean));

        foreach ($clean as $row) {
            $payment = $this->payments->create([
                'payer_type' => PayerType::Other->value,
                'payer_name' => $row['payer_name'],
                'payer_phone' => $row['payer_phone'],
                'method' => $method->value,
                'reference' => $row['reference'],
                'amount' => $row['amount'],
                'received_on' => $row['received_on'],
            ], $by);

            if ($row['student'] !== null) {
                $this->payments->split($payment, Money::cents($row['amount']), $row['received_on'], ['student_id' => $row['student']->id]);
            }
        }

        // Once per pupil at the end, however many of the rows are theirs.
        foreach ($pupils as $id) {
            $this->allocator->settle($id, $by->id);
        }
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return array{0: list<array<string, mixed>>, 1: list<array{row: int, field: string, message: string}>}
     */
    private function check(PaymentMethod $method, array $rows): array
    {
        $keys = array_map(fn (array $row) => PaymentReference::key($method, $row['reference'] ?? null), $rows);
        $recorded = FeePayment::query()->whereIn('reference_key', array_values(array_filter($keys)))->get()->keyBy(fn (FeePayment $p) => Str::lower((string) $p->reference_key));
        $students = Student::query()->whereIn('assessment_no', array_values(array_filter(array_column($rows, 'assessment_no'), fn (string $no) => $no !== '')))
            ->get()->keyBy(fn (Student $s) => Str::lower((string) $s->assessment_no));
        $today = SchoolDate::today();
        $errors = $clean = $seen = [];

        foreach ($rows as $index => $row) {
            $line = $index + 1;
            $fail = function (string $field, string $message) use (&$errors, $line): void {
                $errors[] = ['row' => $line, 'field' => $field, 'message' => $message];
            };

            $date = $this->date($row['received_on'] ?? '');
            if ($date === null) {
                $fail('received_on', 'The date received should look like 2026-03-21 or 21/03/2026.');
            } elseif ($date > $today) {
                $fail('received_on', 'The date received is in the future.');
            } elseif ($date < '2000-01-01') {
                $fail('received_on', 'The date received is too long ago.');
            }

            $amount = $this->amount($row['amount'] ?? '');
            if ($amount === null) {
                $fail('amount', 'The amount should be a number above 0, such as 12500 or 12,500.50.');
            }

            $key = $keys[$index];
            $lower = Str::lower((string) $key);
            if ($key === null) {
                $fail('reference', 'The reference is missing. It is what stops a payment being recorded twice.');
            } elseif (mb_strlen($row['reference']) > 120) {
                $fail('reference', 'The reference is longer than 120 characters.');
            } elseif (isset($seen[$lower])) {
                $fail('reference', "This reference appears twice in the file (row {$seen[$lower]}).");
            } elseif ($recorded->has($lower)) {
                $fail('reference', PaymentReference::message($recorded[$lower]));
            }
            $seen[$lower] ??= $line;

            foreach (['payer_name' => 160, 'payer_phone' => 40] as $field => $max) {
                if (mb_strlen($row[$field] ?? '') > $max) {
                    $fail($field, "This is longer than {$max} characters.");
                }
            }

            $assessment = $row['assessment_no'] ?? '';
            $clean[] = [
                'row' => $line,
                'received_on' => $date,
                'amount' => $amount,
                'reference' => $row['reference'] ?? '',
                'payer_name' => ($row['payer_name'] ?? '') ?: null,
                'payer_phone' => ($row['payer_phone'] ?? '') ?: null,
                'assessment_no' => $assessment === '' ? null : $assessment,
                'student' => $students->get(Str::lower($assessment)),
            ];
        }

        return [$clean, $errors];
    }

    /** @param  array<string, mixed>  $row */
    private function preview(array $row): array
    {
        $student = $row['student'];

        return [
            'amount' => $row['amount'] === null ? null : Money::json(Money::cents($row['amount'])),
            'student' => $student ? ['id' => $student->id, 'full_name' => $student->full_name, 'assessment_no' => $student->assessment_no] : null,
            'unidentified' => $student === null,
        ] + $row;
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) preg_replace('/\s+/u', ' ', (string) $value)) : '';
    }

    private function amount(string $value): ?string
    {
        $value = str_replace([',', ' '], '', $value);

        return preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value) && Money::cents($value) > 0 ? $value : null;
    }

    private function date(string $value): ?string
    {
        foreach (['Y-m-d', 'd/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value);
            } catch (InvalidFormatException) {
                continue;
            }
            // Round-tripping rejects overflow such as 31/02/2026 becoming 3 March.
            if ($date !== null && $date->format($format) === $value) {
                return $date->toDateString();
            }
        }

        return null;
    }
}
