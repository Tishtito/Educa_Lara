<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Finance\Enums\RunStatus;
use App\Domain\Finance\Invoicing\InvoiceRunService;
use App\Domain\Finance\Models\FeeInvoiceRun;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Issues a term's invoices (docs/finance.md). Safe to run twice: each pupil is
 * one transaction and has at most one invoice for a term, so a retry carries on.
 *
 * Unique per run: InvoiceRunService::request() already allows only one live run
 * per term, and a second dispatch of the same run must not work beside the first.
 */
class IssueInvoices implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Below database-long's retry_after (660 s). */
    public int $timeout = 600;

    public int $tries = 2;

    public array $backoff = [30];

    public function __construct(public readonly int $runId)
    {
        $this->onConnection(config('elimupass.queue.long_connection'));
        $this->onQueue('reports');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->runId;
    }

    /** A lost job frees its lock before its run is given up as stale (30 minutes). */
    public function uniqueFor(): int
    {
        return 1500;
    }

    public function handle(InvoiceRunService $runs, TenantManager $tenancy): void
    {
        $run = $tenancy->withoutScope(fn () => FeeInvoiceRun::query()->find($this->runId));

        // Failed means given up on, so another run may be at work on this term.
        if ($run === null || in_array($run->status, [RunStatus::Completed, RunStatus::Failed], true)) {
            return;
        }

        $tenancy->asSchool(School::query()->findOrFail($run->school_id), fn () => $runs->perform($run));
    }

    public function failed(Throwable $e): void
    {
        app(TenantManager::class)->withoutScope(function () use ($e): void {
            $run = FeeInvoiceRun::query()->find($this->runId);

            if ($run !== null && $run->status !== RunStatus::Completed) {
                app(InvoiceRunService::class)->fail($run, $e->getMessage());
            }
        });
    }
}
