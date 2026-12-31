<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Invoicing\InvoiceEmails;
use App\Domain\Finance\Invoicing\NoteService;
use App\Domain\Finance\Invoicing\OpeningBalanceService;
use App\Domain\Finance\Invoicing\StudentRefs;
use App\Domain\Finance\Ledger\LineBalances;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Printing\FeePrinter;
use App\Domain\Finance\Printing\InvoicePages;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Invoices, notes and opening balances: read, print, ask for a note, import. */
class FeeDocumentController extends Controller
{
    use BillingResponses;

    public function __construct(
        private readonly TenantManager $tenancy,
        private readonly LineBalances $balances,
        private readonly InvoicePages $pages,
        private readonly FeePrinter $printer,
        private readonly InvoiceEmails $emails,
    ) {}

    /** GET /finance/documents?type=&status=&student_id=&guardian_id=&term_id=&class_id=&q= */
    public function index(Request $request): JsonResponse
    {
        $search = $request->string('q')->trim()->toString();
        $like = '%'.addcslashes($search, '%_\\').'%';
        $query = FeeDocument::query();

        foreach (['student_id', 'guardian_id', 'term_id', 'class_id'] as $filter) {
            $query->when($request->integer($filter), fn (Builder $q, int $id) => $q->where($filter, $id));
        }
        foreach (['type', 'status'] as $filter) {
            $query->when($request->string($filter)->toString(), fn (Builder $q, string $value) => $q->where($filter, $value));
        }

        $page = $query
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('number', 'like', $like)
                ->orWhere('guardian_name', 'like', $like)
                ->orWhereHas('student', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('full_name', 'like', $like)->orWhere('assessment_no', 'like', $like)))))
            ->with(['student', 'term'])->orderByDesc('id')->paginate($this->perPage($request));

        return $this->paged($page, $this->rows($page->getCollection()));
    }

    public function show(FeeDocument $document): JsonResponse
    {
        $document->load(['student', 'term', 'lines.category', 'relatedDocument', 'creator']);
        $balances = $this->balances->forStudents([(int) $document->student_id]);

        return $this->ok($this->rows(new Collection([$document]))[0] + [
            'lines' => $document->lines->sortBy('id')->values()->map(function (FeeDocumentLine $l) use ($balances): array {
                // Only issued charges have a balance; a credit note's lines are the reduction itself.
                $b = $balances->get($l->id);

                return [
                    'id' => $l->id,
                    'category_name' => $l->category?->name,
                    'description' => $l->description,
                    'amount' => Money::json(Money::cents($l->amount)),
                    'due_on' => $l->due_on?->toDateString(),
                    'against_line_id' => $l->against_line_id,
                    'credited' => Money::json($b?->credited ?? 0),
                    'aid' => Money::json($b?->aid ?? 0),
                    'sponsored' => Money::json($b?->sponsored ?? 0),
                    'paid' => Money::json($b?->paid ?? 0),
                    'outstanding' => Money::json($b?->outstanding() ?? 0),
                ];
            })->all(),
            'related_document' => $document->relatedDocument
                ? ['id' => $document->relatedDocument->id, 'type' => $document->relatedDocument->type->value, 'number' => $document->relatedDocument->number]
                : null,
            'created_by' => $document->creator?->name,
        ] + $this->emails->forShow($document));
    }

    /** POST /finance/documents/{document}/email — the family's invoice for the term, to the guardian billed. */
    public function email(Request $request, FeeDocument $document): JsonResponse
    {
        return $this->ok(['sent_to' => $this->emails->forDocument($document, $request->user()->id)], 202);
    }

    public function print(FeeDocument $document): Response
    {
        $pdf = $this->printer->pdf('invoice', $this->pages->documents(new Collection([$document])));

        return $this->pdf($pdf, Str::slug($document->number ?? "{$document->type->value}-{$document->id}").'.pdf');
    }

    /** GET /finance/guardians/{guardian}/invoice/pdf?term_id= */
    public function guardianInvoice(Request $request, Guardian $guardian): Response
    {
        $data = $request->validate(['term_id' => ['required', 'integer', Rule::exists('terms', 'id')->where('school_id', $this->tenancy->currentOrFail()->id)]]);
        $term = Term::query()->with('academicYear')->findOrFail($data['term_id']);
        $page = $this->pages->guardian($guardian, $term)
            ?? throw new FinanceRuleViolation("{$guardian->name}’s pupils have not been invoiced for {$term->name}.");

        return $this->pdf($this->printer->pdf('guardian-invoice', [$page]), Str::slug("{$guardian->name} {$term->name} invoice").'.pdf');
    }

    /** POST /finance/notes — a debit or credit note, pending until approved. */
    public function storeNote(Request $request, NoteService $notes): JsonResponse
    {
        $schoolId = $this->tenancy->currentOrFail()->id;
        $debit = $request->input('type') === DocumentType::DebitNote->value;

        $data = $request->validate([
            'type' => ['required', Rule::in([DocumentType::DebitNote->value, DocumentType::CreditNote->value])],
            'student_id' => ['required', 'integer', Rule::exists('students', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'term_id' => ['nullable', 'integer', Rule::exists('terms', 'id')->where('school_id', $schoolId)],
            'reason' => ['required', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.amount' => ['required', 'decimal:0,2', 'gt:0', 'max:99999999'],
        ] + ($debit ? [
            'lines.*.fee_category_id' => ['required', 'integer', Rule::exists('fee_categories', 'id')->where('school_id', $schoolId)->where('is_active', true)],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.due_on' => ['required', 'date_format:Y-m-d'],
        ] : [
            'lines.*.against_line_id' => ['required', 'integer', 'distinct', Rule::exists('fee_document_lines', 'id')->where('school_id', $schoolId)],
        ]));

        $lines = array_map(fn (array $l) => ['cents' => Money::cents($l['amount'])] + $l, array_values($data['lines']));
        [$yearId, $termId, $relatedId] = $debit ? $this->debitPeriod(isset($data['term_id']) ? (int) $data['term_id'] : null) : $this->creditPeriod(array_column($lines, 'against_line_id'));

        $note = $notes->request($schoolId, DocumentType::from($data['type']), (int) $data['student_id'], $yearId, $termId, $relatedId, $lines, $data['reason'], $request->user());

        return $this->show($note)->setStatusCode(201);
    }

    /** POST /finance/opening-balances/import — like the pupil import: check everything, then write all or nothing. */
    public function importOpeningBalances(Request $request, OpeningBalanceService $openings): JsonResponse
    {
        $schoolId = $this->tenancy->currentOrFail()->id;
        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->where('school_id', $schoolId)],
            'as_of' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:'.SchoolDate::today()],
            'dry_run' => ['required', 'boolean'],
            'rows' => ['required', 'array', 'min:1', 'max:'.OpeningBalanceService::MAX_ROWS],
            'rows.*' => ['array'],
        ]);

        return $this->ok($openings->import(
            $schoolId, AcademicYear::query()->findOrFail($data['academic_year_id']), $data['as_of'], array_values($data['rows']), $request->boolean('dry_run'), $request->user(),
        ));
    }

    /** @return array{0: int, 1: ?int, 2: null} year, term, related document */
    private function debitPeriod(?int $termId): array
    {
        if ($termId !== null) {
            return [(int) Term::query()->findOrFail($termId)->academic_year_id, $termId, null];
        }

        $yearId = AcademicYear::query()->where('is_current', true)->value('id') ?? throw new FinanceRuleViolation('Choose a term, or set the current academic year first.');

        return [$yearId, null, null];
    }

    /**
     * A credit note belongs to the period of what it reduces, whatever term was sent.
     *
     * @param  list<int>  $lineIds
     * @return array{0: int, 1: ?int, 2: ?int} year, term, related document (when it reduces only one)
     */
    private function creditPeriod(array $lineIds): array
    {
        $documents = FeeDocument::query()->whereHas('lines', fn (Builder $q) => $q->whereIn('id', $lineIds))->orderByDesc('id')->get();
        $terms = $documents->pluck('term_id')->unique();

        return [(int) $documents[0]->academic_year_id, $terms->count() === 1 ? $terms->first() : null, $documents->count() === 1 ? $documents[0]->id : null];
    }

    /** @param  Collection<int, FeeDocument>  $documents  @return list<array<string, mixed>> */
    private function rows(Collection $documents): array
    {
        $owed = [];
        $charges = $documents->filter(fn (FeeDocument $d) => $d->type->isCharge() && $d->status === DocumentStatus::Issued);
        foreach ($charges->isEmpty() ? [] : $this->balances->forStudents($charges->pluck('student_id')->unique()->values()->all()) as $balance) {
            $owed[$balance->line->fee_document_id] = ($owed[$balance->line->fee_document_id] ?? 0) + $balance->outstanding();
        }

        return $documents->map(fn (FeeDocument $d) => [
            'id' => $d->id,
            'type' => $d->type->value,
            'status' => $d->status->value,
            'number' => $d->number,
            // The class it was issued in, not the pupil's class today.
            'student' => StudentRefs::ref($d->student, $d->class_name),
            'guardian_name' => $d->guardian_name,
            'term_name' => $d->term?->name,
            'total' => Money::json(Money::cents($d->total)),
            'outstanding' => Money::json($owed[$d->id] ?? 0),
            'issued_on' => $d->issued_on?->toDateString(),
            'reason' => $d->reason,
        ])->values()->all();
    }
}
