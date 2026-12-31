<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Enums\RunStatus;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeePrintBatch;
use App\Domain\Finance\Printing\FamilyInvoicePrint;
use App\Domain\Finance\Printing\InvoicePrint;
use App\Domain\Finance\Printing\NoticePrint;
use App\Domain\Finance\Printing\PrintSource;
use App\Domain\Finance\Printing\StatementPrint;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Prints many finance documents to one PDF, like GenerateReportCardBatch. */
class GenerateFeePrintBatch implements ShouldQueue
{
    use Queueable;

    /** @var array<string, class-string<PrintSource>> */
    public const SOURCES = [
        'invoices' => InvoicePrint::class,
        'family_invoices' => FamilyInvoicePrint::class,
        'statements' => StatementPrint::class,
        'notices' => NoticePrint::class,
    ];

    /** Below database-long's retry_after (660 s). */
    public int $timeout = 600;

    public int $tries = 2;

    public array $backoff = [30];

    public function __construct(public readonly int $batchId)
    {
        $this->onConnection(config('elimupass.queue.long_connection'));
        $this->onQueue('reports');
        $this->afterCommit();
    }

    public function handle(TenantManager $tenancy, SchoolModules $modules): void
    {
        $batch = $tenancy->withoutScope(fn () => FeePrintBatch::query()->find($this->batchId));

        if ($batch === null || $batch->status === RunStatus::Completed) {
            return;
        }

        $school = School::query()->findOrFail($batch->school_id);

        $tenancy->asSchool($school, function () use ($batch, $school, $modules): void {
            if (! $modules->enabled($school, Modules::FINANCE)) {
                $this->giveUp($batch, 'The school no longer has the Finance module.');

                return;
            }

            $batch->forceFill(['status' => RunStatus::Running, 'started_at' => now(), 'error' => null])->save();

            try {
                ['pdf' => $pdf, 'count' => $count] = app(self::SOURCES[$batch->kind])->render($batch->params);
            } catch (FinanceRuleViolation $e) {
                // A reason for the bursar, not a fault: trying again would say the same.
                $this->giveUp($batch, $e->getMessage());

                return;
            }

            if ($count === 0) {
                $this->giveUp($batch, 'There is nothing to print for this choice.', 0);

                return;
            }

            // Unguessable name, though it is only ever served by the authorised download route.
            $path = "finance/{$school->uuid}/{$batch->id}-".Str::random(16).'.pdf';
            Storage::disk('local')->put($path, $pdf);

            $batch->forceFill([
                'status' => RunStatus::Completed,
                'documents_count' => $count,
                'storage_path' => $path,
                'file_size' => strlen($pdf),
                'finished_at' => now(),
            ])->save();
        });
    }

    public function failed(Throwable $e): void
    {
        app(TenantManager::class)->withoutScope(function () use ($e): void {
            $batch = FeePrintBatch::query()->find($this->batchId);

            if ($batch !== null) {
                $this->giveUp($batch, $e->getMessage());
            }
        });
    }

    private function giveUp(FeePrintBatch $batch, string $why, ?int $count = null): void
    {
        $batch->forceFill(['status' => RunStatus::Failed, 'error' => mb_strimwidth($why, 0, 1000, '…'), 'documents_count' => $count, 'finished_at' => now()])->save();
    }
}
