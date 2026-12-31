<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Enums\Funding;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeScheme;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The scholarships, bursaries and discounts a school offers. */
class FeeSchemeController extends Controller
{
    use BillingResponses;

    /** Suggestions only, added when asked for and editable like any other. */
    private const STARTER = [
        'Government scholarship' => Funding::Sponsor,
        'Donor-funded scholarship' => Funding::Sponsor,
        'Corporate sponsorship' => Funding::Sponsor,
        'School bursary' => Funding::School,
        'Staff concession' => Funding::School,
        'Other fee waiver' => Funding::School,
    ];

    public function __construct(private readonly TenantManager $tenancy) {}

    public function index(): JsonResponse
    {
        $used = FeeAward::query()->distinct()->pluck('fee_scheme_id')->flip();

        return $this->ok(FeeScheme::query()->orderBy('name')->get()->map(fn (FeeScheme $s) => $this->present($s, $used->has($s->id)))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $scheme = FeeScheme::query()->create($request->validate($this->rules()) + ['school_id' => $this->tenancy->currentOrFail()->id]);

        return $this->ok($this->present($scheme->refresh(), false), 201);
    }

    public function update(Request $request, FeeScheme $scheme): JsonResponse
    {
        $data = $request->validate($this->rules($scheme));
        $used = $this->used($scheme);

        if ($used && isset($data['funding']) && $data['funding'] !== $scheme->funding->value) {
            throw new FinanceRuleViolation("{$scheme->name} has awards, so who funds it cannot change. Create another scheme.");
        }

        $scheme->update($data);

        return $this->ok($this->present($scheme, $used));
    }

    public function destroy(FeeScheme $scheme): JsonResponse
    {
        if ($this->used($scheme)) {
            throw new FinanceRuleViolation("{$scheme->name} has awards. Deactivate it instead.");
        }

        $scheme->delete();

        return response()->json(['success' => true, 'message' => 'Scheme deleted.']);
    }

    public function starter(): JsonResponse
    {
        $added = 0;
        foreach (self::STARTER as $name => $funding) {
            $added += FeeScheme::query()->firstOrCreate(['school_id' => $this->tenancy->currentOrFail()->id, 'name' => $name], ['funding' => $funding])->wasRecentlyCreated ? 1 : 0;
        }

        return $this->ok(['added' => $added]);
    }

    private function used(FeeScheme $scheme): bool
    {
        return FeeAward::query()->where('fee_scheme_id', $scheme->id)->exists();
    }

    private function rules(?FeeScheme $scheme = null): array
    {
        $required = $scheme ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:160', Rule::unique('fee_schemes', 'name')->where('school_id', $this->tenancy->currentOrFail()->id)->ignore($scheme)],
            'description' => ['nullable', 'string', 'max:500'],
            'funding' => [$required, Rule::enum(Funding::class)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function present(FeeScheme $scheme, bool $used): array
    {
        return [
            'id' => $scheme->id,
            'name' => $scheme->name,
            'description' => $scheme->description,
            'funding' => $scheme->funding->value,
            'is_active' => $scheme->is_active,
            'in_use' => $used,
        ];
    }
}
