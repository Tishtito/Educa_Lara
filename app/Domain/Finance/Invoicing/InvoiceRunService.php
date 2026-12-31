<?php

declare(strict_types=1);

namespace App\Domain\Finance\Invoicing;

use App\Domain\Academics\Models\Term;
use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Awards\AwardApplier;
use App\Domain\Finance\Awards\AwardCalculator;
use App\Domain\Finance\Enums\RunStatus;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeInvoiceRun;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\People\Models\StudentEnrolment;
use App\Domain\People\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Invoicing a term for the school, some grades or some classes. Running it again
 * invoices only pupils who have no invoice for the term yet.
 */
class InvoiceRunService
{
    /** A run silent for this long was lost (worker killed, deploy). Longer than IssueInvoices::uniqueFor(). */
    private const STALE_MINUTES = 30;

    private const PREVIEW_ROWS = 100;

    private const CHUNK = 100;

    public function __construct(
        private readonly FeeAssessor $assessor,
        private readonly InvoiceDifferences $differences,
        private readonly InvoiceIssuer $issuer,
        private readonly AwardApplier $awards,
        private readonly SchoolModules $modules,
        private readonly InvoiceEmails $emails,
    ) {}

    /**
     * What a run would do, and what earlier invoices would look like now. Writes nothing.
     *
     * @param  array{grade_ids: list<int>, class_ids: list<int>}  $scope
     * @return array<string, mixed>
     */
    public function preview(Term $term, array $scope): array
    {
        $assessments = $this->assessor->assess($term, $this->assessor->pupils($term, $scope));
        $invoiced = $this->invoiced($term, array_keys($assessments));

        $new = array_diff_key($assessments, $invoiced);
        $ready = array_filter($new, fn (PupilAssessment $a) => $a->problem === null);
        $shown = array_slice($ready, 0, self::PREVIEW_ROWS, true);
        $awards = $this->awards->approved(array_keys($shown), (int) $term->academic_year_id, $term->id);

        return [
            'to_invoice' => count($ready),
            'total' => Money::json(array_sum(array_map(fn (PupilAssessment $a) => $a->total(), $ready))),
            'already_invoiced' => count($invoiced),
            'problems' => $this->problems($new),
            'rows' => array_values(array_map(fn (PupilAssessment $a) => [
                'student' => $a->student(),
                'total' => Money::json($a->total()),
                'aid' => Money::json($this->aid($a, $awards->get($a->studentId()) ?? collect())),
                'lines' => array_map(fn (FeeStructureItem $i) => [
                    'category_name' => $i->category?->name,
                    'description' => PupilAssessment::describe($i),
                    'amount' => Money::json(Money::cents($i->amount)),
                    'due_on' => $i->due_on->toDateString(),
                ], $a->items),
            ], $shown)),
            'differences' => $this->differences->present($term, array_intersect_key($assessments, $invoiced)),
            ...$this->emails->reach(array_keys($ready)),
        ];
    }

    /** @param  array{grade_ids: list<int>, class_ids: list<int>}  $scope */
    public function request(Term $term, array $scope, ?string $issuedOn, User $by, bool $emailGuardians = false): FeeInvoiceRun
    {
        return DB::transaction(function () use ($term, $scope, $issuedOn, $by, $emailGuardians): FeeInvoiceRun {
            // One run per term at a time; the term row is the queue for two people pressing the button.
            Term::query()->whereKey($term->id)->lockForUpdate()->first();

            foreach (FeeInvoiceRun::query()->where('term_id', $term->id)->whereIn('status', [RunStatus::Queued, RunStatus::Running])->get() as $run) {
                if ($run->updated_at->gt(now()->subMinutes(self::STALE_MINUTES))) {
                    throw new FinanceRuleViolation("Invoices for {$term->name} are already being issued. Wait for that run to finish.");
                }

                $this->fail($run, 'This run stopped responding and was abandoned. Invoices it had issued stand.');
            }

            return FeeInvoiceRun::query()->create([
                'academic_year_id' => $term->academic_year_id,
                'term_id' => $term->id,
                'scope' => $scope,
                'issued_on' => $issuedOn ?? SchoolDate::today(),
                'email_guardians' => $emailGuardians,
                'status' => RunStatus::Queued,
                'requested_by' => $by->id,
            ]);
        });
    }

    /**
     * The work of IssueInvoices, as the run's school. Each pupil is their own
     * transaction, so a retry after a crash carries on where it stopped.
     */
    public function perform(FeeInvoiceRun $run): void
    {
        $run->forceFill(['status' => RunStatus::Running, 'started_at' => $run->started_at ?? now(), 'error' => null])->save();

        $term = Term::query()->findOrFail($run->term_id);
        $pupils = $this->assessor->pupils($term, $run->scope);
        $problems = [];
        $skipped = 0;

        foreach ($pupils->chunk(self::CHUNK) as $chunk) {
            // Asked again as it goes: the module can be removed while a run waits or works.
            if (! $this->modules->enabled((int) $run->school_id, Modules::FINANCE)) {
                $this->fail($run, 'The school no longer has the Finance module, so the run stopped. Invoices already issued stand.');

                return;
            }

            [$issuedNow, $problemsNow] = $this->issueChunk($run, $term, $chunk->values());
            $problems = [...$problems, ...$problemsNow];
            $skipped += $chunk->count() - $issuedNow - count($problemsNow);

            $this->recordProgress($run, $skipped, $problems);
        }

        $this->recordProgress($run, $skipped, $problems);

        // Before it counts as completed: a retry does not come back to a finished run.
        if ($run->email_guardians) {
            $this->emails->forRun($run, $run->requested_by);
        }

        $run->forceFill(['status' => RunStatus::Completed, 'finished_at' => now()])->save();
    }

    public function fail(FeeInvoiceRun $run, string $why): void
    {
        $run->forceFill(['status' => RunStatus::Failed, 'error' => mb_strimwidth($why, 0, 1000, '…'), 'finished_at' => now()])->save();
    }

    /**
     * @param  Collection<int, StudentEnrolment>  $pupils
     * @return array{0: int, 1: list<array{student: array<string, mixed>, reason: string}>} invoices of this run in the chunk, problems
     */
    private function issueChunk(FeeInvoiceRun $run, Term $term, Collection $pupils): array
    {
        $assessments = $this->assessor->assess($term, $pupils);
        $invoiced = $this->invoiced($term, array_keys($assessments));
        // Issued by an earlier attempt of this same run: counted as its own, not as skipped.
        $mine = count(array_filter($invoiced, fn (?int $runId) => $runId === $run->id));
        $new = array_diff_key($assessments, $invoiced);

        foreach ($new as $assessment) {
            if ($assessment->problem === null && $this->issuer->issue($run, $term, $assessment) !== null) {
                $mine++;
            }
        }

        return [$mine, $this->problems($new)];
    }

    /** Counted from the invoices themselves, so a retried run still adds up. */
    private function recordProgress(FeeInvoiceRun $run, int $skipped, array $problems): void
    {
        $issued = FeeDocument::query()->where('fee_invoice_run_id', $run->id);

        $run->forceFill([
            'invoices_count' => (clone $issued)->count(),
            'total' => (clone $issued)->sum('total'),
            'skipped_count' => $skipped,
            'problems' => $problems,
            'updated_at' => now(),
        ])->save();
    }

    /** @param  list<int>  $studentIds  @return array<int, ?int> student id => the run that invoiced them */
    private function invoiced(Term $term, array $studentIds): array
    {
        // By invoice_key, the rule that allows one invoice per pupil and term.
        return FeeDocument::query()->whereIn('invoice_key', array_map(fn (int $id) => "{$id}:{$term->id}", $studentIds))
            ->pluck('fee_invoice_run_id', 'student_id')->all();
    }

    /** @param  array<int, PupilAssessment>  $assessments  @return list<array{student: array<string, mixed>, reason: string}> */
    private function problems(array $assessments): array
    {
        return array_values(array_map(
            fn (PupilAssessment $a) => ['student' => $a->student(), 'reason' => $a->problem],
            array_filter($assessments, fn (PupilAssessment $a) => $a->problem !== null),
        ));
    }

    private function aid(PupilAssessment $assessment, Collection $awards): int
    {
        $lines = array_map(function (FeeStructureItem $i): array {
            $cents = Money::cents($i->amount);

            return ['category' => $i->category, 'net' => $cents, 'left' => $cents];
        }, $assessment->items);

        return array_sum(array_column(AwardCalculator::share($awards, $lines), 'cents'));
    }
}
