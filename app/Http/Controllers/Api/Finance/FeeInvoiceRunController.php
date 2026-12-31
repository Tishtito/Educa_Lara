<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Invoicing\InvoiceDifferences;
use App\Domain\Finance\Invoicing\InvoiceEmails;
use App\Domain\Finance\Invoicing\InvoiceRunService;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeInvoiceRun;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use App\Jobs\IssueInvoices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Invoicing a term: preview, run on the queue, and notes for what changed since. */
class FeeInvoiceRunController extends Controller
{
    use BillingResponses;

    public function __construct(
        private readonly TenantManager $tenancy,
        private readonly InvoiceRunService $runs,
        private readonly InvoiceEmails $emails,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        [$term, $scope] = $this->validated($request);

        return $this->ok($this->runs->preview($term, $scope));
    }

    public function store(Request $request): JsonResponse
    {
        [$term, $scope, $issuedOn] = $this->validated($request);
        $email = (bool) ($request->validate(['email_guardians' => ['sometimes', 'boolean']])['email_guardians'] ?? false);
        $run = $this->runs->request($term, $scope, $issuedOn, $request->user(), $email);
        IssueInvoices::dispatch($run->id);

        return $this->ok($this->present($run->fresh(['term', 'requester'])), 202);
    }

    public function index(Request $request): JsonResponse
    {
        $page = FeeInvoiceRun::query()->with(['term', 'requester'])->orderByDesc('id')->paginate($this->perPage($request));

        return $this->paged($page, $page->getCollection()->map($this->present(...))->all());
    }

    public function show(FeeInvoiceRun $run): JsonResponse
    {
        return $this->ok($this->present($run->load(['term', 'requester'])) + ['emails' => $this->emails->counts($run)]);
    }

    /** GET /finance/invoice-runs/{run}/families — who was emailed, and who could not be. */
    public function families(FeeInvoiceRun $run): JsonResponse
    {
        return $this->ok($this->emails->families($run));
    }

    /** POST /finance/invoice-runs/{run}/email — the families not emailed for this run yet. */
    public function email(Request $request, FeeInvoiceRun $run): JsonResponse
    {
        return $this->ok($this->emails->requestForRun($run, $request->user()->id), 202);
    }

    public function adjust(Request $request, InvoiceDifferences $differences): JsonResponse
    {
        $schoolId = $this->tenancy->currentOrFail()->id;
        $data = $request->validate([
            'term_id' => ['required', 'integer', Rule::exists('terms', 'id')->where('school_id', $schoolId)],
            'student_ids' => ['required', 'array', 'min:1', 'max:500'],
            'student_ids.*' => ['integer', 'distinct', Rule::exists('students', 'id')->where('school_id', $schoolId)],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $notes = $differences->adjust($schoolId, Term::query()->findOrFail($data['term_id']), array_map(intval(...), $data['student_ids']), $data['reason'], $request->user());

        return $this->ok(['notes' => array_map(fn (FeeDocument $n) => [
            'id' => $n->id, 'type' => $n->type->value, 'student_id' => $n->student_id, 'total' => Money::json(Money::cents($n->total)), 'status' => $n->status->value,
        ], $notes)], 201);
    }

    /** @return array{0: Term, 1: array{grade_ids: list<int>, class_ids: list<int>}, 2: ?string} */
    private function validated(Request $request): array
    {
        $schoolId = $this->tenancy->currentOrFail()->id;
        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->where('school_id', $schoolId)],
            'term_id' => ['required', 'integer', Rule::exists('terms', 'id')->where('school_id', $schoolId)->where('academic_year_id', $request->integer('academic_year_id'))],
            'grade_ids' => ['nullable', 'array', 'max:100'],
            // Grades are platform-wide, not a school's own.
            'grade_ids.*' => ['integer', Rule::exists('grades', 'id')],
            'class_ids' => ['nullable', 'array', 'max:500'],
            'class_ids.*' => ['integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)],
            'issued_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.SchoolDate::today()],
        ]);
        $ids = fn (string $key) => array_values(array_unique(array_map(intval(...), $data[$key] ?? [])));

        return [Term::query()->findOrFail($data['term_id']), ['grade_ids' => $ids('grade_ids'), 'class_ids' => $ids('class_ids')], $data['issued_on'] ?? null];
    }

    private function present(FeeInvoiceRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status->value,
            'term_name' => $run->term->name,
            'scope' => $run->scope,
            'issued_on' => $run->issued_on->toDateString(),
            'invoices_count' => $run->invoices_count,
            'skipped_count' => $run->skipped_count,
            'total' => Money::json(Money::cents($run->total)),
            'problems' => $run->problems ?? [],
            'error' => $run->error,
            'requested_by' => $run->requester?->name,
            'created_at' => $run->created_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }
}
