<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Models\FeeRefund;
use App\Domain\Finance\Payments\PaymentPresenter;
use App\Domain\Finance\Payments\Refunds;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\StoreRefundRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Money given back, or a deposit used for fees. Asked for here, done when approved (RefundApproval). */
class FeeRefundController extends Controller
{
    public function __construct(private readonly PaymentPresenter $presenter) {}

    /** GET /finance/refunds?status=&student_id=&page=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', Rule::enum(ApprovalStatus::class)]]);

        $page = FeeRefund::query()
            ->when($request->string('status')->toString(), fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($request->integer('student_id'), fn (Builder $q, int $id) => $q->where('student_id', $id))
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page') ?: 50, 1), 200));

        return response()->json([
            'success' => true,
            'data' => $this->presenter->refunds($page->getCollection()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** POST /finance/refunds */
    public function store(StoreRefundRequest $request, Refunds $refunds): JsonResponse
    {
        $refund = $refunds->request($request->validated(), $request->user());

        return response()->json(['success' => true, 'data' => $this->presenter->refunds($refund->newCollection([$refund]))[0]], 201);
    }
}
