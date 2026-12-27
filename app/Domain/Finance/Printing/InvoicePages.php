<?php

declare(strict_types=1);

namespace App\Domain\Finance\Printing;

use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Ledger\LineBalance;
use App\Domain\Finance\Ledger\LineBalances;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeAwardApplication;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\Tenancy\Models\SchoolSetting;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Collection;

/** The $page arrays of finance.invoice (every billing document) and finance.guardian-invoice. */
class InvoicePages
{
    private const TITLES = [
        'invoice' => 'Invoice',
        'debit_note' => 'Debit note',
        'credit_note' => 'Credit note',
        'opening_balance' => 'Opening balance',
    ];

    public function __construct(
        private readonly LineBalances $balances,
        private readonly TenantManager $tenancy,
    ) {}

    /** @param  Collection<int, FeeDocument>  $documents  @return list<array<string, mixed>> */
    public function documents(Collection $documents): array
    {
        $bodies = $this->bodies($documents);
        $instructions = $this->paymentInstructions();

        return $documents->map(fn (FeeDocument $d) => $bodies[$d->id] + [
            'title' => self::TITLES[$d->type->value].($d->status === DocumentStatus::Issued ? '' : ' ('.($d->status === DocumentStatus::Pending ? 'not approved' : 'rejected').')'),
            'reason' => $d->reason,
            'related' => $d->relatedDocument?->number,
            'is_charge' => $d->type->isCharge(),
            'instructions' => $d->type->isCharge() ? $instructions : null,
        ])->values()->all();
    }

    /** One invoice for the pupils a guardian pays for. Null when they have no charges for the term. */
    public function guardian(Guardian $guardian, Term $term): ?array
    {
        $students = GuardianLink::query()->where('guardian_id', $guardian->id)->where('is_primary', true)->pluck('student_id')->all();
        $documents = FeeDocument::query()->whereIn('student_id', $students)->where('term_id', $term->id)
            ->where('status', DocumentStatus::Issued)->whereIn('type', DocumentType::charges())
            ->orderBy('issued_on')->orderBy('id')->get();

        if ($documents->isEmpty()) {
            return null;
        }

        $bodies = $this->bodies($documents);
        $pupils = $documents->sortBy(fn (FeeDocument $d) => [$d->student->full_name, $d->id])->groupBy('student_id')->map(fn ($own) => [
            'name' => $own->first()->student->full_name,
            'class_name' => $own->first()->class_name,
            'assessment_no' => $own->first()->student->assessment_no,
            'documents' => $own->map(fn (FeeDocument $d) => $bodies[$d->id])->values()->all(),
            'due' => $own->sum(fn (FeeDocument $d) => $bodies[$d->id]['due']),
        ])->values()->all();

        return [
            'title' => 'Family invoice',
            'guardian' => $guardian->name,
            'phone' => $guardian->phone,
            'term' => "{$term->name}, {$term->academicYear->name}",
            'pupils' => $pupils,
            'due' => array_sum(array_column($pupils, 'due')),
            'instructions' => $this->paymentInstructions(),
        ];
    }

    /** @return array<int, array<string, mixed>> by document id; amounts in cents */
    private function bodies(Collection $documents): array
    {
        $documents->load(['lines.category', 'student', 'term.academicYear', 'academicYear', 'relatedDocument']);
        $balances = $this->balances->forStudents($documents->pluck('student_id')->unique()->values()->all());
        $aid = FeeAwardApplication::query()->whereIn('student_id', $documents->pluck('student_id')->unique())->whereNull('reversed_on')
            ->with('award.scheme')->get()->groupBy('fee_document_line_id');

        $bodies = [];
        foreach ($documents as $document) {
            $lines = $document->lines->sortBy(fn (FeeDocumentLine $l) => [$l->due_on?->toDateString() ?? '', $l->id]);
            $own = $lines->map(fn (FeeDocumentLine $l) => $balances->get($l->id))->filter();

            $bodies[$document->id] = [
                'number' => $document->number,
                'issued_on' => $document->issued_on,
                'student' => $document->student->full_name,
                'assessment_no' => $document->student->assessment_no,
                'class_name' => $document->class_name,
                'guardian' => $document->guardian_name,
                'term' => ($document->term ? $document->term->name.', ' : '').$document->academicYear->name,
                'lines' => $lines->map(fn (FeeDocumentLine $l) => [
                    'category' => $l->category?->name,
                    'description' => $l->description,
                    'due_on' => $l->due_on,
                    'amount' => Money::cents($l->amount),
                ])->values()->all(),
                'total' => Money::cents($document->total),
                'credited' => (int) $own->sum(fn (LineBalance $b) => $b->credited),
                'aid' => $this->aidByScheme($aid, $lines->pluck('id')->all()),
                'paid' => (int) $own->sum(fn (LineBalance $b) => $b->paid),
                'due' => (int) $own->sum(fn (LineBalance $b) => $b->outstanding()),
            ];
        }

        return $bodies;
    }

    /** @return array<string, int> scheme name => cents */
    private function aidByScheme(\Illuminate\Support\Collection $applications, array $lineIds): array
    {
        $totals = [];

        foreach ($lineIds as $lineId) {
            foreach ($applications->get($lineId, []) as $application) {
                $name = $application->award->scheme->name;
                $totals[$name] = ($totals[$name] ?? 0) + Money::cents($application->amount);
            }
        }

        return $totals;
    }

    private function paymentInstructions(): ?string
    {
        // Not tenant-scoped, so it names its school.
        $value = SchoolSetting::query()->where('school_id', $this->tenancy->currentOrFail()->id)->where('key', 'finance.settings')->first()?->value;
        $text = is_array($value) ? ($value['payment_instructions'] ?? null) : null;

        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }
}
