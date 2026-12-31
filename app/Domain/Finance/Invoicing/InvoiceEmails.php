<?php

declare(strict_types=1);

namespace App\Domain\Finance\Invoicing;

use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Enums\RunStatus;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeInvoiceEmail;
use App\Domain\Finance\Models\FeeInvoiceRun;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Models\GuardianLink;
use App\Notifications\Finance\InvoiceEmail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Emails families their invoice for a term: one email a family, to the primary
 * guardian, whatever is left to pay. Never by itself: somebody ticked the box
 * when issuing, or asked for it later.
 */
class InvoiceEmails
{
    /**
     * One worker sends every email and builds every PDF. Spaced out, a big
     * school's invoices let a password reset through, and stay inside what mail
     * providers accept from one sender.
     */
    private const SECONDS_APART = 3;

    /**
     * Queues the run's families who have not been emailed for it. Asked again,
     * it sends only to those who failed or have an address since.
     *
     * @return array{queued: int, no_email: int}
     */
    public function forRun(FeeInvoiceRun $run, ?int $userId): array
    {
        return DB::transaction(function () use ($run, $userId): array {
            // Two people pressing the button: the second finds the first's rows.
            FeeInvoiceRun::query()->whereKey($run->id)->lockForUpdate()->first();
            $families = $this->families($run)['families'];
            $due = array_values(array_filter($families, fn (array $f) => in_array($f['status'], ['none', FeeInvoiceEmail::FAILED], true)));

            foreach ($due as $i => $family) {
                $this->queue($run->school_id, $family['guardian_id'], $run->term_id, $run->id, $family['email'], $userId, $i * self::SECONDS_APART);
            }

            return ['queued' => count($due), 'no_email' => count(array_filter($families, fn (array $f) => $f['status'] === 'no_email'))];
        });
    }

    /** For the button: a run still at work would send to half its families. */
    public function requestForRun(FeeInvoiceRun $run, int $userId): array
    {
        if (in_array($run->status, [RunStatus::Queued, RunStatus::Running], true)) {
            throw new FinanceRuleViolation('Invoices are still being issued. Email them when the run has finished.');
        }

        return $this->forRun($run, $userId);
    }

    /** Emails the family of one invoice, again if need be. @return string the address */
    public function forDocument(FeeDocument $document, int $userId): string
    {
        if (! $this->emailable($document)) {
            throw new FinanceRuleViolation('Only an issued invoice or debit note of a term can be emailed.');
        }

        return DB::transaction(function () use ($document, $userId): string {
            if ($document->fee_invoice_run_id !== null) {
                FeeInvoiceRun::query()->whereKey($document->fee_invoice_run_id)->lockForUpdate()->first();
            }
            $guardian = $this->guardians([$document->student_id])->get($document->student_id)
                ?? throw new FinanceRuleViolation('This pupil has no guardian to email. Add one under Finance set-up.');
            Guardian::query()->whereKey($guardian->id)->lockForUpdate()->first();

            if (! self::usable($guardian->email)) {
                throw new FinanceRuleViolation("{$guardian->name} has no usable email address.");
            }
            if (FeeInvoiceEmail::query()->where('guardian_id', $guardian->id)->where('term_id', $document->term_id)->waiting()->exists()) {
                throw new FinanceRuleViolation("An invoice email to {$guardian->name} is already on its way.");
            }

            $this->queue($document->school_id, $guardian->id, $document->term_id, $document->fee_invoice_run_id, $guardian->email, $userId, 0);

            return $guardian->email;
        });
    }

    /**
     * Who the run's invoices are for, by name, and where each email stands.
     *
     * @return array{families: list<array{guardian_id: int, name: string, phone: ?string, email: ?string, status: string, error: ?string, students: list<array<string, mixed>>}>, without_guardian: list<array<string, mixed>>}
     *                                                                                                                                                                                                                          status: sent | queued | failed | no_email | none
     */
    public function families(FeeInvoiceRun $run): array
    {
        $documents = FeeDocument::query()->where('fee_invoice_run_id', $run->id)->where('status', DocumentStatus::Issued)->with('student')->orderBy('id')->get();
        $guardians = $this->guardians($documents->pluck('student_id')->all());
        $emails = FeeInvoiceEmail::query()->where('fee_invoice_run_id', $run->id)->orderBy('id')->get()->groupBy('guardian_id');
        $ref = fn (FeeDocument $d) => StudentRefs::ref($d->student, $d->class_name);

        [$with, $without] = $documents->partition(fn (FeeDocument $d) => $guardians->has($d->student_id));

        return [
            'families' => $with->groupBy(fn (FeeDocument $d) => $guardians->get($d->student_id)->id)->map(function (Collection $own) use ($guardians, $emails, $ref): array {
                $guardian = $guardians->get($own->first()->student_id);
                [$status, $error] = $this->standing($guardian, $emails->get($guardian->id) ?? collect());

                return [
                    'guardian_id' => $guardian->id, 'name' => $guardian->name, 'phone' => $guardian->phone, 'email' => $guardian->email,
                    'status' => $status, 'error' => $error, 'students' => $own->map($ref)->values()->all(),
                ];
            })->sortBy('name')->values()->all(),
            'without_guardian' => $without->map($ref)->values()->all(),
        ];
    }

    /** @return array{asked: bool, families: int, sent: int, queued: int, failed: int, no_email: int, to_send: int, without_guardian: int} */
    public function counts(FeeInvoiceRun $run): array
    {
        ['families' => $families, 'without_guardian' => $without] = $this->families($run);
        $by = array_count_values(array_column($families, 'status')) + ['sent' => 0, 'queued' => 0, 'failed' => 0, 'no_email' => 0, 'none' => 0];

        return [
            'asked' => $run->email_guardians, 'families' => count($families),
            'sent' => $by['sent'], 'queued' => $by['queued'], 'failed' => $by['failed'], 'no_email' => $by['no_email'],
            'to_send' => $by['failed'] + $by['none'], 'without_guardian' => count($without),
        ];
    }

    /** @param  list<int>  $studentIds  @return array{families: int, families_with_email: int} */
    public function reach(array $studentIds): array
    {
        $guardians = $this->guardians($studentIds)->unique('id');

        return ['families' => $guardians->count(), 'families_with_email' => $guardians->filter(fn (Guardian $g) => self::usable($g->email))->count()];
    }

    /** Where the email button would send this document, and the last one sent. */
    public function forShow(FeeDocument $document): array
    {
        $guardian = $this->emailable($document) ? $this->guardians([$document->student_id])->get($document->student_id) : null;
        $last = $guardian === null ? null
            : FeeInvoiceEmail::query()->where('guardian_id', $guardian->id)->where('term_id', $document->term_id)->orderByDesc('id')->first();

        return [
            'email_to' => $guardian === null ? null : ['name' => $guardian->name, 'email' => self::usable($guardian->email) ? $guardian->email : null],
            'last_emailed' => $last === null ? null : [
                'status' => $last->state(), 'recipient' => $last->recipient, 'error' => $last->error,
                'at' => ($last->sent_at ?? $last->created_at)->toIso8601String(),
            ],
        ];
    }

    public static function usable(?string $email): bool
    {
        return filter_var((string) $email, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function emailable(FeeDocument $document): bool
    {
        return $document->status === DocumentStatus::Issued && $document->term_id !== null
            && in_array($document->type, [DocumentType::Invoice, DocumentType::DebitNote], true);
    }

    /** @param  Collection<int, FeeInvoiceEmail>  $emails  @return array{0: string, 1: ?string} */
    private function standing(Guardian $guardian, Collection $emails): array
    {
        return match (true) {
            // Sent once is sent, whatever became of a second one.
            $emails->contains(fn (FeeInvoiceEmail $e) => $e->status === FeeInvoiceEmail::SENT) => ['sent', null],
            $emails->contains(fn (FeeInvoiceEmail $e) => $e->isWaiting()) => ['queued', null],
            ! self::usable($guardian->email) => ['no_email', null],
            $emails->isNotEmpty() => ['failed', $emails->last()->error ?? 'It was never sent.'],
            default => ['none', null],
        };
    }

    private function queue(int $schoolId, int $guardianId, int $termId, ?int $runId, string $address, ?int $userId, int $delay): void
    {
        // Given up on: were its job to turn up after all, it finds it is not wanted.
        FeeInvoiceEmail::query()->where('guardian_id', $guardianId)->where('term_id', $termId)->where('status', FeeInvoiceEmail::QUEUED)
            ->get()->reject->isWaiting()->each->fail('It was never sent.');

        $at = now()->addSeconds($delay);
        $email = FeeInvoiceEmail::query()->create([
            'school_id' => $schoolId, 'guardian_id' => $guardianId, 'term_id' => $termId, 'fee_invoice_run_id' => $runId,
            'recipient' => $address, 'status' => FeeInvoiceEmail::QUEUED, 'send_after' => $at, 'sent_by' => $userId,
        ]);

        Notification::route('mail', $address)->notify((new InvoiceEmail($schoolId, $email->id))->delay($at));
    }

    /**
     * The guardian billed for each pupil today, as on the family invoice.
     *
     * @param  list<int>  $studentIds
     * @return Collection<int, Guardian> by pupil
     */
    private function guardians(array $studentIds): Collection
    {
        return GuardianLink::query()->with('guardian')->whereIn('student_id', $studentIds)->where('is_primary', true)->get()
            ->mapWithKeys(fn (GuardianLink $l) => [$l->student_id => $l->guardian]);
    }
}
