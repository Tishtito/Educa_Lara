<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Enums\StructureStatus;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeStructure;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\Finance\Models\FeeStructureTarget;
use App\Domain\Finance\Models\StudentOptionalFee;
use App\Domain\People\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Preparing fee structures. Only drafts change; approval happens in
 * Approvals\StructureApproval. Every change locks the structure row first, so a
 * draft cannot be edited while somebody else submits it.
 */
class StructureService
{
    public function __construct(private readonly ApprovalService $approvals) {}

    /** @param  array<string, mixed>  $data  validated by StructureRequest */
    public function create(int $schoolId, array $data, User $by): FeeStructure
    {
        return DB::transaction(function () use ($schoolId, $data, $by): FeeStructure {
            $structure = FeeStructure::query()->create([
                'school_id' => $schoolId,
                'academic_year_id' => $data['academic_year_id'],
                'name' => $data['name'],
                'notes' => $data['notes'] ?? null,
                'status' => StructureStatus::Draft,
                'created_by' => $by->id,
            ]);
            $this->write($structure, $data);

            return $structure;
        });
    }

    /** @param  array<string, mixed>  $data  validated by StructureRequest */
    public function update(FeeStructure $structure, array $data): FeeStructure
    {
        return DB::transaction(function () use ($structure, $data): FeeStructure {
            $structure = $this->lockDraft($structure, 'changed');

            // A version replaces its predecessor, which is only meaningful in the same year.
            if ($structure->previous_id !== null && (int) $data['academic_year_id'] !== $structure->academic_year_id) {
                throw ValidationException::withMessages(['academic_year_id' => 'A new version stays in the same year. Copy the structure to use it in another year.']);
            }

            $structure->fill(['academic_year_id' => $data['academic_year_id'], 'name' => $data['name'], 'notes' => $data['notes'] ?? null]);
            $structure->updated_at = now();   // items may have changed when the row itself did not
            $structure->save();
            $this->write($structure, $data);

            return $structure;
        });
    }

    public function delete(FeeStructure $structure): void
    {
        DB::transaction(fn () => $this->lockDraft($structure, 'deleted')->delete());
    }

    public function submit(FeeStructure $structure, User $by): FeeStructure
    {
        return DB::transaction(function () use ($structure, $by): FeeStructure {
            $structure = $this->lockDraft($structure, 'submitted');
            $items = $structure->items()->with('category')->get();

            if ($items->isEmpty() || $structure->targets()->doesntExist()) {
                throw new FinanceRuleViolation('Add at least one charge and one grade or class before submitting.');
            }

            $inactive = $items->first(fn (FeeStructureItem $i) => ! $i->category->is_active);
            if ($inactive !== null) {
                throw new FinanceRuleViolation("{$inactive->category->name} is no longer active. Remove it from the structure or activate it first.");
            }

            $structure->fill(['status' => StructureStatus::Submitted])->save();
            $this->approvals->request(
                ApprovalSubject::Structure,
                $structure->id,
                "Fee structure: {$structure->name}".($structure->version > 1 ? " (version {$structure->version})" : ''),
                $by,
                (int) $items->sum(fn (FeeStructureItem $i) => Money::cents($i->amount)),
                $structure->notes === null ? null : Str::limit($structure->notes, 480),
            );

            return $structure;
        });
    }

    /** Item keys are kept, so pupils who take an optional item still take it, and differences can be compared. */
    public function newVersion(FeeStructure $structure, User $by): FeeStructure
    {
        return DB::transaction(function () use ($structure, $by): FeeStructure {
            $structure = FeeStructure::query()->lockForUpdate()->findOrFail($structure->id);

            if ($structure->status !== StructureStatus::Approved) {
                throw new FinanceRuleViolation($structure->status === StructureStatus::Superseded
                    ? 'A newer version has replaced this structure. Start from that one.'
                    : 'Only an approved structure needs a new version. Edit this one instead.');
            }

            if (FeeStructure::query()->where('previous_id', $structure->id)->exists()) {
                throw new FinanceRuleViolation('A new version of this structure is already being prepared. Finish or delete that one.');
            }

            return $this->duplicate($structure, [
                'academic_year_id' => $structure->academic_year_id,
                'name' => $structure->name,
                'version' => $structure->version + 1,
                'previous_id' => $structure->id,
            ], $by, fn (FeeStructureItem $item) => []);
        });
    }

    /** Last year's fees as a starting point: a separate structure, so its items get their own keys. */
    public function copy(FeeStructure $structure, AcademicYear $year, string $name, User $by): FeeStructure
    {
        $from = $structure->academicYear;
        $terms = $year->terms()->get()->keyBy('term_number');
        $items = $structure->items()->with('term')->get();

        $missing = $items->map(fn (FeeStructureItem $i) => $i->term->term_number)->unique()->reject(fn (int $n) => $terms->has($n))->sort();
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['academic_year_id' => "{$year->name} has no term ".$missing->implode(', ').'. Add it first.']);
        }

        $shift = $this->calendarYear($year) - $this->calendarYear($from);

        return DB::transaction(function () use ($structure, $year, $name, $by, $terms, $shift): FeeStructure {
            $keys = [];
            $copy = $this->duplicate($structure, [
                'academic_year_id' => $year->id,
                'name' => $name,
                'version' => 1,
                'previous_id' => null,
            ], $by, function (FeeStructureItem $item) use ($terms, $shift, &$keys): array {
                $key = (string) Str::uuid();
                if ($item->is_optional) {
                    $keys[$item->item_key] = $key;
                }

                return [
                    'item_key' => $key,
                    'term_id' => $terms[$item->term->term_number]->id,
                    'due_on' => $item->due_on->addYearsNoOverflow($shift)->toDateString(),   // 29 February becomes the 28th
                ];
            });

            // Pupils who take transport this year are taken to want it next year.
            // Only the class's pupils of that year are ever charged for it.
            StudentOptionalFee::query()->whereIn('item_key', array_keys($keys))->orderBy('id')->chunk(500, function ($taken) use ($keys, $by): void {
                StudentOptionalFee::query()->insert($taken->map(fn (StudentOptionalFee $t) => [
                    'school_id' => $t->school_id, 'student_id' => $t->student_id, 'item_key' => $keys[$t->item_key],
                    'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now(),
                ])->all());
            });

            return $copy;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  callable(FeeStructureItem): array<string, mixed>  $change  what differs on each copied item
     */
    private function duplicate(FeeStructure $structure, array $attributes, User $by, callable $change): FeeStructure
    {
        $copy = FeeStructure::query()->create($attributes + [
            'school_id' => $structure->school_id,
            'status' => StructureStatus::Draft,
            'notes' => $structure->notes,
            'created_by' => $by->id,
        ]);

        foreach ($structure->targets()->with('schoolClass')->get() as $target) {
            // A class deleted since then has no pupils to charge.
            if ($target->class_id === null || $target->schoolClass !== null) {
                FeeStructureTarget::query()->create(['fee_structure_id' => $copy->id] + $target->only(['school_id', 'grade_id', 'class_id']));
            }
        }

        foreach ($structure->items()->with('term')->orderBy('sort_order')->orderBy('id')->get() as $item) {
            FeeStructureItem::query()->create($change($item) + ['fee_structure_id' => $copy->id] + $item->only([
                'school_id', 'item_key', 'fee_category_id', 'term_id', 'description', 'amount', 'due_on', 'residence', 'fee_student_category_id', 'is_optional', 'sort_order',
            ]));
        }

        return $copy;
    }

    private function lockDraft(FeeStructure $structure, string $done): FeeStructure
    {
        $structure = FeeStructure::query()->lockForUpdate()->findOrFail($structure->id);

        return match ($structure->status) {
            StructureStatus::Draft => $structure,
            StructureStatus::Submitted => throw new FinanceRuleViolation("This structure is waiting for approval and cannot be {$done}. Reject it first."),
            default => throw new FinanceRuleViolation("This structure is {$structure->status->value} and cannot be {$done}. Make a new version instead."),
        };
    }

    /** @param  array<string, mixed>  $data */
    private function write(FeeStructure $structure, array $data): void
    {
        $structure->targets()->delete();
        foreach ($data['targets'] as $target) {
            FeeStructureTarget::query()->create([
                'school_id' => $structure->school_id,
                'fee_structure_id' => $structure->id,
                'grade_id' => $target['grade_id'] ?? null,
                'class_id' => $target['class_id'] ?? null,
            ]);
        }

        $existing = $structure->items()->get()->keyBy('item_key');
        $kept = [];

        foreach (array_values($data['items']) as $i => $row) {
            $key = $row['item_key'] ?? null;

            // A key says "the same charge": one from elsewhere would hand this
            // item the pupils who opted in to something else.
            if ($key !== null && ! $existing->has($key)) {
                throw ValidationException::withMessages(["items.{$i}.item_key" => 'This item does not belong to this structure.']);
            }

            $item = $key === null ? new FeeStructureItem(['item_key' => (string) Str::uuid()]) : $existing[$key];
            $item->fill([
                'school_id' => $structure->school_id,
                'fee_structure_id' => $structure->id,
                'fee_category_id' => $row['fee_category_id'],
                'term_id' => $row['term_id'],
                'description' => $row['description'] ?? null,
                'amount' => Money::decimal(Money::cents($row['amount'])),
                'due_on' => $row['due_on'],
                'residence' => $row['residence'] ?? null,
                'fee_student_category_id' => $row['fee_student_category_id'] ?? null,
                'is_optional' => (bool) ($row['is_optional'] ?? false),
                'sort_order' => $i,
            ])->save();
            $kept[] = $item->id;
        }

        $structure->items()->whereKeyNot($kept)->delete();
    }

    /** The year's dates are optional, but its name is "2026" everywhere so far. */
    private function calendarYear(AcademicYear $year): int
    {
        if ($year->starts_on !== null) {
            return $year->starts_on->year;
        }

        if (preg_match('/\b(\d{4})\b/', $year->name, $m)) {
            return (int) $m[1];
        }

        throw ValidationException::withMessages(['academic_year_id' => "Give {$year->name} a start date first, so the due dates can be moved."]);
    }
}
