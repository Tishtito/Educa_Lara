<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Payments\PaymentImport;
use App\Domain\Finance\Payments\PaymentPresenter;
use App\Domain\Finance\Payments\PaymentRecorder;
use App\Domain\Finance\Payments\PaymentReversals;
use App\Domain\Finance\Payments\ReceiptPage;
use App\Domain\Finance\Printing\FeePrinter;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\PaymentRules;
use App\Http\Requests\Finance\RecordPaymentRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Money received (docs/finance.md, "Payments"). Payments are never edited or deleted, only reversed. */
class FeePaymentController extends Controller
{
    public function __construct(
        private readonly PaymentRecorder $payments,
        private readonly PaymentPresenter $presenter,
        private readonly TenantManager $tenancy,
    ) {}

    /** GET /finance/payments?from=&to=&method=&status=&q=&student_id=&fee_sponsor_id=&unidentified=1&page=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'status' => ['nullable', Rule::enum(PaymentStatus::class)],
        ]);

        $query = $this->filtered($request);
        $page = (clone $query)->with(['splits.student', 'recorder'])
            ->orderByDesc('received_on')->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page') ?: 50, 1), 200));

        return response()->json([
            'success' => true,
            'data' => $this->presenter->rows($page->getCollection()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'totals' => $this->totals($query),
            ],
        ]);
    }

    /** POST /finance/payments */
    public function store(RecordPaymentRequest $request): JsonResponse
    {
        $payment = $this->payments->record($request->validated(), $request->user());

        // 200: this form was sent before, and that payment is the answer.
        return $this->respond($payment, $payment->wasRecentlyCreated ? 201 : 200);
    }

    /** GET /finance/payments/{payment} */
    public function show(FeePayment $payment): JsonResponse
    {
        return $this->respond($payment);
    }

    /** GET /finance/payments/{payment}/pdf */
    public function pdf(FeePayment $payment, ReceiptPage $receipt, FeePrinter $printer): Response
    {
        return response($printer->pdf('receipt', [$receipt->build($payment)]), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$payment->number.'.pdf"',
        ]);
    }

    /** POST /finance/payments/{payment}/splits: whose the unidentified money is. */
    public function identify(Request $request, FeePayment $payment): JsonResponse
    {
        $validator = validator($request->all(), PaymentRules::splits($this->tenancy->currentOrFail()->id, true), PaymentRules::messages());
        $validator->after(fn ($v) => $v->errors()->isEmpty() ? PaymentRules::sharesAddUp($v, $request->input('splits')) : null);

        return $this->respond($this->payments->identify($payment, $validator->validate()['splits'], $request->user()));
    }

    /** PUT /finance/splits/{split}/allocations. A sponsor's split takes application_id in place of line_id. */
    public function allocate(Request $request, FeePaymentSplit $split): JsonResponse
    {
        $schoolId = $this->tenancy->currentOrFail()->id;
        [$key, $exists] = $split->fee_sponsor_id === null
            ? ['line_id', Rule::exists('fee_document_lines', 'id')->where('school_id', $schoolId)]
            : ['application_id', Rule::exists('fee_award_applications', 'id')->where('school_id', $schoolId)->where('fee_sponsor_id', $split->fee_sponsor_id)->whereNull('reversed_on')];

        $data = $request->validate([
            'allocations' => ['present', 'array', 'list', 'max:500'],
            "allocations.*.{$key}" => ['bail', 'required', 'integer', 'distinct', $exists],
            'allocations.*.amount' => PaymentRules::amount(),
        ], PaymentRules::messages());

        return $this->respond($this->payments->reallocate($split, $data['allocations'], $request->user()));
    }

    /** POST /finance/payments/{payment}/reversal: asks; ReversalApproval does it. */
    public function reversal(Request $request, FeePayment $payment, PaymentReversals $reversals): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $reversals->request($payment, $data['reason'], $request->user());

        return $this->respond($payment, 201);
    }

    /** POST /finance/payments/import */
    public function import(Request $request, PaymentImport $import): JsonResponse
    {
        $data = $request->validate([
            'dry_run' => ['required', 'boolean'],
            'method' => ['required', 'string', Rule::in(array_column(PaymentMethod::recordable(), 'value'))],
            'rows' => ['required', 'array', 'list', 'max:'.PaymentImport::MAX_ROWS],
            'rows.*' => ['array'],
        ]);

        return response()->json(['success' => true, 'data' => $import->import(PaymentMethod::from($data['method']), $data['rows'], $request->boolean('dry_run'), $request->user())]);
    }

    private function respond(FeePayment $payment, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->presenter->detail($payment)], $status);
    }

    /** @return Builder<FeePayment> */
    private function filtered(Request $request): Builder
    {
        $like = '%'.addcslashes($request->string('q')->trim()->toString(), '%_\\').'%';

        return FeePayment::query()
            ->when($request->string('from')->toString(), fn (Builder $q, string $from) => $q->where('received_on', '>=', $from))
            ->when($request->string('to')->toString(), fn (Builder $q, string $to) => $q->where('received_on', '<=', $to))
            ->when($request->string('method')->toString(), fn (Builder $q, string $method) => $q->where('method', $method))
            ->when($request->string('status')->toString(), fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($request->integer('student_id'), fn (Builder $q, int $id) => $q->whereHas('splits', fn (Builder $q) => $q->where('student_id', $id)))
            // Theirs whoever handed it over, and whatever they were called then.
            ->when($request->integer('fee_sponsor_id'), fn (Builder $q, int $id) => $q->where(fn (Builder $q) => $q
                ->where('fee_sponsor_id', $id)->orWhereHas('splits', fn (Builder $q) => $q->where('fee_sponsor_id', $id))))
            ->when($request->boolean('unidentified'), fn (Builder $q) => $q->where('status', PaymentStatus::Recorded)
                ->where('amount', '>', fn ($sub) => $sub->from('fee_payment_splits as shares')->selectRaw('COALESCE(SUM(shares.amount), 0)')
                    ->whereColumn('shares.fee_payment_id', 'fee_payments.id')->whereNull('shares.reversed_on')))
            ->when($like !== '%%', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('number', 'like', $like)
                ->orWhere('reference', 'like', $like)
                // As references are compared: without the spaces somebody typed.
                ->orWhere('reference_key', 'like', '%:'.str_replace(' ', '', $like))
                ->orWhere('payer_name', 'like', $like)
                ->orWhere('payer_phone', 'like', $like)
                ->orWhereHas('splits.student', fn (Builder $q) => $q->where('full_name', 'like', $like)->orWhere('assessment_no', 'like', $like))));
    }

    /**
     * Of everything the filters match, not only this page. Reversed payments
     * and money that was not received (opening credits, deposits used) are left out of "received".
     *
     * @param  Builder<FeePayment>  $query
     * @return array{received: float, unidentified: float}
     */
    private function totals(Builder $query): array
    {
        $standing = (clone $query)->where('status', PaymentStatus::Recorded);
        $shared = FeePaymentSplit::query()->whereNull('reversed_on')->whereIn('fee_payment_id', (clone $standing)->select('id'))->sum('amount');

        return [
            'received' => Money::json(Money::cents((string) (clone $standing)->whereIn('method', PaymentMethod::recordable())->sum('amount'))),
            'unidentified' => Money::json(Money::cents((string) (clone $standing)->sum('amount')) - Money::cents((string) $shared)),
        ];
    }
}
