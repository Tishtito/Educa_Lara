<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Enums\StructureStatus;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeStructure;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\Finance\Models\FeeStructureTarget;
use App\Domain\Finance\Setup\StructureService;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\StructureRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** What each grade or class is charged in a year: drafted, submitted, approved, replaced by a new version. */
class FeeStructureController extends Controller
{
    public function __construct(
        private readonly StructureService $structures,
        private readonly ApprovalService $approvals,
        private readonly TenantManager $tenancy,
    ) {}

    /** GET /finance/structures?academic_year_id=&status= */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['academic_year_id' => ['nullable', 'integer'], 'status' => ['nullable', Rule::enum(StructureStatus::class)]]);

        $rows = FeeStructure::query()
            ->when($request->integer('academic_year_id'), fn ($q, int $id) => $q->where('academic_year_id', $id))
            ->when($request->string('status')->toString(), fn ($q, string $status) => $q->where('status', $status))
            ->with($this->relations())->withCount('items')->withSum('items', 'amount')
            ->orderByDesc('academic_year_id')->orderBy('name')->orderByDesc('version')
            ->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn (FeeStructure $s) => $this->summary($s))]);
    }

    /** GET /finance/structures/{structure} */
    public function show(FeeStructure $structure): JsonResponse
    {
        return $this->one($structure);
    }

    /** POST /finance/structures */
    public function store(StructureRequest $request): JsonResponse
    {
        return $this->one($this->structures->create($this->tenancy->currentOrFail()->id, $request->validated(), $request->user()), 201);
    }

    /** PUT /finance/structures/{structure} */
    public function update(StructureRequest $request, FeeStructure $structure): JsonResponse
    {
        return $this->one($this->structures->update($structure, $request->validated()));
    }

    /** DELETE /finance/structures/{structure} */
    public function destroy(FeeStructure $structure): JsonResponse
    {
        $this->structures->delete($structure);

        return response()->json(['success' => true, 'message' => 'Draft deleted.']);
    }

    /** POST /finance/structures/{structure}/submit */
    public function submit(Request $request, FeeStructure $structure): JsonResponse
    {
        return $this->one($this->structures->submit($structure, $request->user()));
    }

    /** POST /finance/structures/{structure}/new-version */
    public function newVersion(Request $request, FeeStructure $structure): JsonResponse
    {
        return $this->one($this->structures->newVersion($structure, $request->user()), 201);
    }

    /** POST /finance/structures/{structure}/copy */
    public function copy(Request $request, FeeStructure $structure): JsonResponse
    {
        $data = $request->validate([
            'academic_year_id' => [
                'required', 'integer', Rule::notIn([$structure->academic_year_id]),
                Rule::exists('academic_years', 'id')->where('school_id', $this->tenancy->currentOrFail()->id),
            ],
            'name' => ['required', 'string', 'max:160'],
        ], ['academic_year_id.not_in' => 'Choose a different year to copy into.']);

        $year = AcademicYear::query()->findOrFail($data['academic_year_id']);

        return $this->one($this->structures->copy($structure, $year, $data['name'], $request->user()), 201);
    }

    private function one(FeeStructure $structure, int $status = 200): JsonResponse
    {
        $structure = FeeStructure::query()->with($this->relations())->withCount('items')->withSum('items', 'amount')->findOrFail($structure->id);
        $items = $structure->items()->with(['category', 'term', 'studentCategory'])->orderBy('sort_order')->orderBy('id')->get();

        return response()->json(['success' => true, 'data' => $this->summary($structure) + [
            'notes' => $structure->notes,
            'previous_id' => $structure->previous_id,
            'pending_approval_id' => $this->approvals->pending(ApprovalSubject::Structure, $structure->id)?->id,
            'items' => $items->map(fn (FeeStructureItem $item) => [
                'id' => $item->id,
                'item_key' => $item->item_key,
                'fee_category_id' => $item->fee_category_id,
                'category_name' => $item->category->name,
                'kind' => $item->category->kind->value,
                'term_id' => $item->term_id,
                'term_name' => $item->term->name,
                'description' => $item->description,
                'amount' => Money::json(Money::cents($item->amount)),
                'due_on' => $item->due_on->toDateString(),
                'residence' => $item->residence?->value,
                'fee_student_category_id' => $item->fee_student_category_id,
                'student_category_name' => $item->studentCategory?->name,
                'is_optional' => $item->is_optional,
            ]),
        ]], $status);
    }

    /** @return array<int|string, mixed> */
    private function relations(): array
    {
        return ['academicYear', 'creator', 'approver', 'targets.grade', 'targets.schoolClass' => fn ($q) => $q->withTrashed()];
    }

    /** @return array<string, mixed> */
    private function summary(FeeStructure $structure): array
    {
        return [
            'id' => $structure->id,
            'name' => $structure->name,
            'version' => $structure->version,
            'status' => $structure->status->value,
            'academic_year_id' => $structure->academic_year_id,
            'academic_year' => $structure->academicYear->name,
            'targets' => $structure->targets->map(fn (FeeStructureTarget $t) => [
                'grade_id' => $t->grade_id,
                'class_id' => $t->class_id,
                'name' => $t->grade?->name ?? $t->schoolClass?->name,
            ])->values(),
            'total' => Money::json(Money::cents($structure->items_sum_amount)),
            'items_count' => (int) $structure->items_count,
            'created_by' => $structure->creator?->name,
            'approved_by' => $structure->approver?->name,
            'approved_at' => $structure->approved_at?->toIso8601String(),
            'updated_at' => $structure->updated_at?->toIso8601String(),
        ];
    }
}
