<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Billing\Mpesa\Phone;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\Finance\Setup\GuardianService;
use App\Domain\Finance\Setup\GuardianSync;
use App\Domain\Finance\Setup\StudentBriefs;
use App\Domain\People\Models\Student;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Parents and guardians, and whose pupils they are. */
class GuardianController extends Controller
{
    public function __construct(
        private readonly GuardianService $guardians,
        private readonly StudentBriefs $briefs,
        private readonly TenantManager $tenancy,
    ) {}

    /** GET /finance/guardians?q=&needs_review=1&page=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $search = $request->string('q')->trim()->toString();
        $like = '%'.addcslashes($search, '%_\\').'%';

        $page = Guardian::query()
            ->when($request->boolean('needs_review'), fn ($q) => $q->where('needs_review', true))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', $like)
                ->orWhere('phone', 'like', $like)
                ->orWhere('email', 'like', $like)
                // However it was typed: 0712..., 712... or +254 712...
                ->when(Phone::normalise($search), fn ($q, string $phone) => $q->orWhere('phone_norm', $phone))
                ->orWhereHas('students', fn ($q) => $q->where('full_name', 'like', $like)->orWhere('assessment_no', 'like', $like))))
            // Those sharing a phone sit together while they are being reviewed.
            ->when($request->boolean('needs_review'), fn ($q) => $q->orderBy('phone_norm'))
            ->orderBy('name')->orderBy('id')
            ->paginate(min(max($request->integer('per_page') ?: 50, 1), 200));

        return response()->json([
            'success' => true,
            'data' => $this->present($page->getCollection()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** GET /finance/guardians/{guardian} */
    public function show(Guardian $guardian): JsonResponse
    {
        return $this->one($guardian);
    }

    /** POST /finance/guardians */
    public function store(Request $request): JsonResponse
    {
        return $this->one($this->guardians->create($this->tenancy->currentOrFail()->id, $request->validate($this->rules('required'))), 201);
    }

    /** PATCH /finance/guardians/{guardian} */
    public function update(Request $request, Guardian $guardian): JsonResponse
    {
        return $this->one($this->guardians->update($guardian, $request->validate($this->rules('sometimes', 'required'))));
    }

    /** POST /finance/guardians/{guardian}/students */
    public function addStudent(Request $request, Guardian $guardian): JsonResponse
    {
        $data = $request->validate([
            'student_id' => ['required', 'integer', Rule::exists('students', 'id')->where('school_id', $this->tenancy->currentOrFail()->id)->whereNull('deleted_at')],
            'relationship' => ['nullable', 'string', 'max:40'],
            'is_primary' => ['nullable', 'boolean'],
        ]);
        $this->guardians->link(
            $guardian,
            Student::query()->findOrFail($data['student_id']),
            $data['relationship'] ?? null,
            isset($data['is_primary']) ? $request->boolean('is_primary') : null,
        );

        return $this->one($guardian);
    }

    /** DELETE /finance/guardians/{guardian}/students/{student} */
    public function removeStudent(Guardian $guardian, Student $student): JsonResponse
    {
        $this->guardians->unlink($guardian, $student);

        return $this->one($guardian);
    }

    /** POST /finance/guardians/{guardian}/merge — answers with the guardian that is left. */
    public function merge(Request $request, Guardian $guardian): JsonResponse
    {
        $data = $request->validate([
            'into_id' => ['required', 'integer', Rule::exists('guardians', 'id')->where('school_id', $this->tenancy->currentOrFail()->id)],
        ]);

        return $this->one($this->guardians->merge($guardian, Guardian::query()->findOrFail($data['into_id'])));
    }

    /** POST /finance/guardians/{guardian}/keep */
    public function keep(Guardian $guardian): JsonResponse
    {
        return $this->one($this->guardians->keep($guardian));
    }

    /** POST /finance/guardians/sync */
    public function sync(GuardianSync $sync): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $sync->run()]);
    }

    /** @return array<string, list<mixed>> */
    private function rules(string ...$namePresence): array
    {
        return [
            'name' => [...$namePresence, 'string', 'max:160'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
        ];
    }

    private function one(Guardian $guardian, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->present(collect([$guardian]))[0]], $status);
    }

    /**
     * @param  Collection<int, Guardian>  $guardians
     * @return list<array<string, mixed>>
     */
    private function present(Collection $guardians): array
    {
        $links = GuardianLink::query()->whereIn('guardian_id', $guardians->pluck('id'))->whereHas('student')->orderBy('id')->get();
        $students = $this->briefs->for($links->pluck('student_id'));
        $links = $links->groupBy('guardian_id');

        return $guardians->map(fn (Guardian $g) => [
            'id' => $g->id,
            'name' => $g->name,
            'phone' => $g->phone,
            'email' => $g->email,
            'needs_review' => $g->needs_review,
            'students' => ($links->get($g->id) ?? collect())->map(fn (GuardianLink $l) => $students[$l->student_id] + [
                'relationship' => $l->relationship,
                'is_primary' => $l->is_primary,
            ])->values()->all(),
        ])->values()->all();
    }
}
