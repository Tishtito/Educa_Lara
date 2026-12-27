<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Awards\SponsorAccounts;
use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Invoicing\StudentRefs;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeAwardApplication;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Models\FeeRefund;
use App\Domain\Finance\Models\FeeSponsor;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Who pays part of pupils' fees, and what each still owes. */
class FeeSponsorController extends Controller
{
    use BillingResponses;

    public function __construct(
        private readonly TenantManager $tenancy,
        private readonly SponsorAccounts $accounts,
    ) {}

    public function index(): JsonResponse
    {
        $sponsors = FeeSponsor::query()->orderBy('name')->get();
        $balances = $this->accounts->balances($sponsors->modelKeys());
        $used = $this->used($sponsors->modelKeys());

        return $this->ok($sponsors->map(fn (FeeSponsor $s) => $this->present($s, $balances[$s->id], isset($used[$s->id])))->all());
    }

    public function show(FeeSponsor $sponsor, StudentRefs $students): JsonResponse
    {
        $applications = $this->accounts->applications($sponsor->id);
        $paid = $this->accounts->paid($applications->modelKeys());
        $refs = $students->for($applications->pluck('student_id'));

        $waiting = FeeRefund::query()->where('fee_sponsor_id', $sponsor->id)->where('status', ApprovalStatus::Pending)->sum('amount');

        return $this->ok($this->one($sponsor) + ['refunds_waiting' => Money::json(Money::cents((string) $waiting)), 'applications' => $applications->map(fn (FeeAwardApplication $a) => [
            'id' => $a->id,
            'student' => $refs[$a->student_id],
            'scheme' => $a->award->scheme->name,
            'document_number' => $a->line->document->number,
            'description' => $a->line->description,
            'amount' => Money::json(Money::cents($a->amount)),
            'paid' => Money::json($paid[$a->id] ?? 0),
            'applied_on' => $a->applied_on->toDateString(),
        ])->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $sponsor = FeeSponsor::query()->create($request->validate($this->rules()) + ['school_id' => $this->tenancy->currentOrFail()->id]);

        return $this->ok($this->one($sponsor->refresh()), 201);
    }

    public function update(Request $request, FeeSponsor $sponsor): JsonResponse
    {
        $sponsor->update($request->validate($this->rules($sponsor)));

        return $this->ok($this->one($sponsor));
    }

    public function destroy(FeeSponsor $sponsor): JsonResponse
    {
        if ($this->used([$sponsor->id]) !== []) {
            throw new FinanceRuleViolation("{$sponsor->name} has awards or payments. Deactivate it instead.");
        }

        $sponsor->delete();

        return response()->json(['success' => true, 'message' => 'Sponsor deleted.']);
    }

    /** @param  list<int>  $ids  @return array<int, true> */
    private function used(array $ids): array
    {
        $used = [];

        foreach ([FeeAward::class, FeePayment::class, FeePaymentSplit::class] as $model) {
            foreach ($model::query()->whereIn('fee_sponsor_id', $ids)->distinct()->pluck('fee_sponsor_id') as $id) {
                $used[$id] = true;
            }
        }

        return $used;
    }

    private function rules(?FeeSponsor $sponsor = null): array
    {
        return [
            'name' => [$sponsor ? 'sometimes' : 'required', 'string', 'max:160', Rule::unique('fee_sponsors', 'name')->where('school_id', $this->tenancy->currentOrFail()->id)->ignore($sponsor)],
            'contact_name' => ['nullable', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:190'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function one(FeeSponsor $sponsor): array
    {
        return $this->present($sponsor, $this->accounts->balances([$sponsor->id])[$sponsor->id], $this->used([$sponsor->id]) !== []);
    }

    /** @param  array{owed: int, paid: int, balance: int, held: int}  $balance */
    private function present(FeeSponsor $sponsor, array $balance, bool $used): array
    {
        return [
            'id' => $sponsor->id,
            'name' => $sponsor->name,
            'contact_name' => $sponsor->contact_name,
            'phone' => $sponsor->phone,
            'email' => $sponsor->email,
            'is_active' => $sponsor->is_active,
            'in_use' => $used,
            'owed' => Money::json($balance['owed']),
            'paid' => Money::json($balance['paid']),
            'balance' => Money::json($balance['balance']),
            'held' => Money::json($balance['held']),
        ];
    }
}
