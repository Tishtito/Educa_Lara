<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Reports\BalanceNotices;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ReportFilterRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Balance notices to parents: who would get one, and sending them. */
class NoticesController extends Controller
{
    public function __construct(private readonly BalanceNotices $notices) {}

    public function preview(ReportFilterRequest $request): JsonResponse
    {
        $request->validate(['min_balance' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'], 'overdue_only' => ['nullable', 'boolean']]);

        return response()->json(['success' => true, 'data' => $this->notices->preview(
            $request->id('class_id'), Money::cents($request->input('min_balance')), $request->boolean('overdue_only'),
        )]);
    }

    public function store(Request $request, TenantManager $tenancy): JsonResponse
    {
        $data = $request->validate([
            'guardian_ids' => ['required', 'array', 'min:1', 'max:2000'],
            'guardian_ids.*' => ['integer', 'distinct', Rule::exists('guardians', 'id')->where('school_id', $tenancy->currentOrFail()->id)],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['success' => true, 'data' => $this->notices->send(
            array_map(intval(...), $data['guardian_ids']), $data['message'] ?? null, $request->user()->id,
        )]);
    }
}
