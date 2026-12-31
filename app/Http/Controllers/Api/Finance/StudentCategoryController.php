<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\Finance\Models\FeeStudentCategory;
use App\Domain\Finance\Models\StudentFeeProfile;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Groups of pupils charged differently. */
class StudentCategoryController extends Controller
{
    public function __construct(private readonly TenantManager $tenancy) {}

    /** GET /finance/student-categories */
    public function index(): JsonResponse
    {
        $rows = FeeStudentCategory::query()->orderBy('name')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn (FeeStudentCategory $c) => $this->present($c))]);
    }

    /** POST /finance/student-categories */
    public function store(Request $request): JsonResponse
    {
        $category = FeeStudentCategory::query()->create(
            $request->validate($this->rules()) + ['school_id' => $this->tenancy->currentOrFail()->id, 'is_active' => true],
        );

        return response()->json(['success' => true, 'data' => $this->present($category)], 201);
    }

    /** PATCH /finance/student-categories/{studentCategory} */
    public function update(Request $request, FeeStudentCategory $studentCategory): JsonResponse
    {
        $studentCategory->fill($request->validate($this->rules($studentCategory)))->save();

        return response()->json(['success' => true, 'data' => $this->present($studentCategory)]);
    }

    /** DELETE /finance/student-categories/{studentCategory} */
    public function destroy(FeeStudentCategory $studentCategory): JsonResponse
    {
        DB::transaction(function () use ($studentCategory): void {
            // Locked: deleting would silently clear it from a profile saved at the same moment.
            $category = FeeStudentCategory::query()->lockForUpdate()->findOrFail($studentCategory->id);

            if ($this->inUse($category)) {
                throw new FinanceRuleViolation("{$category->name} is in use. Deactivate it instead.");
            }

            $category->delete();
        });

        return response()->json(['success' => true, 'message' => 'Pupil category deleted.']);
    }

    /** @return array<string, list<mixed>> */
    private function rules(?FeeStudentCategory $category = null): array
    {
        return [
            'name' => [
                ...($category === null ? ['required'] : ['sometimes', 'required']), 'string', 'max:120',
                Rule::unique('fee_student_categories')->where('school_id', $this->tenancy->currentOrFail()->id)->ignore($category?->id),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    private function inUse(FeeStudentCategory $category): bool
    {
        return StudentFeeProfile::query()->where('fee_student_category_id', $category->id)->exists()
            || FeeStructureItem::query()->where('fee_student_category_id', $category->id)->exists();
    }

    /** @return array<string, mixed> */
    private function present(FeeStudentCategory $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'description' => $category->description,
            'is_active' => $category->is_active,
            'in_use' => $this->inUse($category),
        ];
    }
}
