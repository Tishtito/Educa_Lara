<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Awards\AwardService;
use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Finance\Enums\Funding;
use App\Domain\Finance\Invoicing\StudentRefs;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeCategory;
use App\Domain\Finance\Models\FeeScheme;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Pupils' awards. Approving one happens in the approvals queue. */
class FeeAwardController extends Controller
{
    use BillingResponses;

    public function __construct(
        private readonly TenantManager $tenancy,
        private readonly AwardService $awards,
        private readonly StudentRefs $students,
    ) {}

    /** GET /finance/awards?student_id=&scheme_id=&status=&academic_year_id= */
    public function index(Request $request): JsonResponse
    {
        $page = FeeAward::query()
            ->when($request->integer('student_id'), fn ($q, int $id) => $q->where('student_id', $id))
            ->when($request->integer('scheme_id'), fn ($q, int $id) => $q->where('fee_scheme_id', $id))
            ->when($request->integer('academic_year_id'), fn ($q, int $id) => $q->where('academic_year_id', $id))
            ->when($request->string('status')->toString(), fn ($q, string $status) => $q->where('status', $status))
            ->orderByDesc('id')->paginate($this->perPage($request));

        return $this->paged($page, $this->present($page->getCollection()));
    }

    public function store(Request $request): JsonResponse
    {
        $schoolId = $this->tenancy->currentOrFail()->id;
        $data = $request->validate([
            'student_id' => ['required', 'integer', Rule::exists('students', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'fee_scheme_id' => ['required', 'integer', Rule::exists('fee_schemes', 'id')->where('school_id', $schoolId)],
            'fee_sponsor_id' => ['nullable', 'integer', Rule::exists('fee_sponsors', 'id')->where('school_id', $schoolId)->where('is_active', true)],
            'academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->where('school_id', $schoolId)],
            'term_id' => ['nullable', 'integer', Rule::exists('terms', 'id')->where('school_id', $schoolId)->where('academic_year_id', $request->integer('academic_year_id'))],
            'value_type' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'decimal:0,2', 'gt:0', $request->input('value_type') === 'percent' ? 'max:100' : 'max:99999999'],
            'category_ids' => ['nullable', 'array', 'max:200'],
            // Deposits are given back, so an award on one would mean nothing.
            'category_ids.*' => ['integer', Rule::exists((new FeeCategory)->getTable(), 'id')->where('school_id', $schoolId)->where('kind', FeeKind::Income->value)],
            // Leaves room in the same column for why it was ended.
            'reason' => ['required', 'string', 'max:300'],
        ]);

        $sponsored = FeeScheme::query()->findOrFail($data['fee_scheme_id'])->funding === Funding::Sponsor;
        if ($sponsored !== isset($data['fee_sponsor_id'])) {
            throw ValidationException::withMessages(['fee_sponsor_id' => $sponsored
                ? 'Choose the sponsor who pays for this scheme.'
                : 'The school funds this scheme, so it has no sponsor.']);
        }

        return $this->ok($this->present(collect([$this->awards->request($schoolId, $data, $request->user())]))[0], 201);
    }

    public function end(Request $request, FeeAward $award): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:190']]);

        return $this->ok($this->present(collect([$this->awards->end($award, $data['reason'])]))[0]);
    }

    /** @param  Collection<int, FeeAward>  $awards  @return list<array<string, mixed>> */
    private function present(Collection $awards): array
    {
        $awards = FeeAward::query()->whereIn('id', $awards->pluck('id'))
            ->with(['scheme', 'sponsor', 'term', 'categories', 'creator', 'approver'])
            ->withSum(['applications as applied' => fn ($q) => $q->whereNull('reversed_on')], 'amount')
            ->orderByDesc('id')->get();
        $refs = $this->students->for($awards->pluck('student_id'));

        return $awards->map(fn (FeeAward $a) => [
            'id' => $a->id,
            'student' => $refs[$a->student_id],
            'scheme' => ['id' => $a->scheme->id, 'name' => $a->scheme->name, 'funding' => $a->scheme->funding->value],
            'sponsor' => $a->sponsor ? ['id' => $a->sponsor->id, 'name' => $a->sponsor->name] : null,
            'academic_year_id' => $a->academic_year_id,
            'term_id' => $a->term_id,
            'term_name' => $a->term?->name,
            'value_type' => $a->value_type,
            'value' => Money::json(Money::cents($a->value)),
            'categories' => $a->categories->map(fn (FeeCategory $c) => ['id' => $c->id, 'name' => $c->name])->all(),
            'status' => $a->status->value,
            'reason' => $a->reason,
            'applied_total' => Money::json(Money::cents((string) $a->getAttribute('applied'))),
            'created_by' => $a->creator?->name,
            'approved_by' => $a->approver?->name,
        ])->all();
    }
}
