<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Academics\Models\SchoolClass;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\Finance\Models\StudentOptionalFee;
use App\Domain\Finance\Setup\ClassPupils;
use App\Domain\Finance\Setup\StructureResolver;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Which pupils of a class take each optional charge (transport, a tour). */
class OptionalItemController extends Controller
{
    public function __construct(
        private readonly StructureResolver $structures,
        private readonly ClassPupils $pupils,
        private readonly TenantManager $tenancy,
    ) {}

    /** GET /finance/optional-items?academic_year_id=&class_id= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate($this->scopeRules());
        $items = $this->items((int) $data['class_id'], (int) $data['academic_year_id']);
        $pupils = $this->pupils->enrolled((int) $data['academic_year_id'], (int) $data['class_id']);
        $taken = StudentOptionalFee::query()
            ->whereIn('student_id', array_keys($pupils))->whereIn('item_key', $items->pluck('item_key'))
            ->get()->groupBy('student_id');

        return response()->json(['success' => true, 'data' => [
            'items' => $items->map(fn (FeeStructureItem $item) => [
                'item_key' => $item->item_key,
                'category_name' => $item->category->name,
                'description' => $item->description,
                'term_id' => $item->term_id,
                'term_name' => $item->term->name,
                'amount' => Money::json(Money::cents($item->amount)),
            ])->values(),
            'students' => array_values(array_map(fn (array $pupil) => [
                'student' => $pupil,
                'item_keys' => ($taken->get($pupil['id']) ?? collect())->pluck('item_key')->values(),
            ], $pupils)),
        ]]);
    }

    /** PUT /finance/optional-items/{itemKey} */
    public function update(Request $request, string $itemKey): JsonResponse
    {
        $data = $request->validate($this->scopeRules() + [
            'student_ids' => ['present', 'array', 'list', 'max:1000'],
            'student_ids.*' => ['integer', 'distinct'],
        ]);
        $classId = (int) $data['class_id'];
        $yearId = (int) $data['academic_year_id'];

        abort_unless($this->items($classId, $yearId)->contains('item_key', $itemKey), 404);

        $ofClass = array_keys($this->pupils->enrolled($yearId, $classId));
        $chosen = array_map(intval(...), $data['student_ids']);

        if (array_diff($chosen, $ofClass) !== []) {
            throw ValidationException::withMessages(['student_ids' => 'Some of these pupils are not in this class.']);
        }

        DB::transaction(function () use ($itemKey, $ofClass, $chosen, $request): void {
            // Only this class's pupils: a grade's structure is shared by its other classes.
            StudentOptionalFee::query()->where('item_key', $itemKey)->whereIn('student_id', array_diff($ofClass, $chosen))->delete();

            foreach ($chosen as $studentId) {
                StudentOptionalFee::query()->firstOrCreate(
                    ['school_id' => $this->tenancy->currentOrFail()->id, 'student_id' => $studentId, 'item_key' => $itemKey],
                    ['created_by' => $request->user()->id],
                );
            }
        });

        return response()->json(['success' => true, 'data' => ['item_key' => $itemKey, 'student_ids' => $chosen]]);
    }

    /** @return Collection<int, FeeStructureItem> */
    private function items(int $classId, int $yearId): Collection
    {
        $structure = $this->structures->forClass(SchoolClass::query()->findOrFail($classId), $yearId);

        return $structure?->items()->where('is_optional', true)->with(['category', 'term'])->orderBy('sort_order')->get() ?? collect();
    }

    /** @return array<string, list<mixed>> */
    private function scopeRules(): array
    {
        $schoolId = $this->tenancy->currentOrFail()->id;

        return [
            'academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->where('school_id', $schoolId)],
            'class_id' => ['required', 'integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
        ];
    }
}
