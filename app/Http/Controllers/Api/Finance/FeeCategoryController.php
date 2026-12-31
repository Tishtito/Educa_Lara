<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Finance\Models\FeeCategory;
use App\Domain\Finance\Setup\FeeCategoryService;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The school's fee types. */
class FeeCategoryController extends Controller
{
    public function __construct(
        private readonly FeeCategoryService $categories,
        private readonly TenantManager $tenancy,
    ) {}

    /** GET /finance/fee-categories */
    public function index(): JsonResponse
    {
        $rows = FeeCategory::query()->orderBy('sort_order')->orderBy('name')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn (FeeCategory $c) => $this->present($c))]);
    }

    /** POST /finance/fee-categories */
    public function store(Request $request): JsonResponse
    {
        $category = $this->categories->create($this->tenancy->currentOrFail()->id, $request->validate($this->rules()));

        return response()->json(['success' => true, 'data' => $this->present($category)], 201);
    }

    /** PATCH /finance/fee-categories/{feeCategory} */
    public function update(Request $request, FeeCategory $feeCategory): JsonResponse
    {
        $category = $this->categories->update($feeCategory, $request->validate($this->rules($feeCategory)));

        return response()->json(['success' => true, 'data' => $this->present($category)]);
    }

    /** DELETE /finance/fee-categories/{feeCategory} */
    public function destroy(FeeCategory $feeCategory): JsonResponse
    {
        $this->categories->delete($feeCategory);

        return response()->json(['success' => true, 'message' => 'Fee type deleted.']);
    }

    /** POST /finance/fee-categories/starter */
    public function starter(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['added' => $this->categories->addStarter($this->tenancy->currentOrFail()->id)]]);
    }

    /** @return array<string, list<mixed>> */
    private function rules(?FeeCategory $category = null): array
    {
        $presence = $category === null ? ['required'] : ['sometimes', 'required'];

        return [
            'name' => [...$presence, 'string', 'max:120', Rule::unique('fee_categories')->where('school_id', $this->tenancy->currentOrFail()->id)->ignore($category?->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'kind' => [...$presence, Rule::enum(FeeKind::class)],
            'sort_order' => ['sometimes', 'required', 'integer', 'between:0,65535'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function present(FeeCategory $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'description' => $category->description,
            'kind' => $category->kind->value,
            'sort_order' => (int) $category->sort_order,
            'is_active' => $category->is_active,
            'in_use' => $this->categories->inUse($category),
        ];
    }
}
