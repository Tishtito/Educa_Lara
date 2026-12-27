<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Finance\Enums\RunStatus;
use App\Domain\Finance\Models\FeePrintBatch;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Printed batches are a convenience copy, made again on request: the documents
 * themselves are the record. They name pupils, so they are not kept for long.
 */
class PruneFeePrintBatches extends Command
{
    protected $signature = 'fees:prune-batches {--days=7 : Keep finished batches this many days}';

    protected $description = 'Delete old finance print batch PDFs and their records';

    public function handle(TenantManager $tenancy): int
    {
        $cutoff = now()->subDays(max(1, (int) $this->option('days')));

        $pruned = $tenancy->withoutScope(function () use ($cutoff) {
            $count = 0;

            FeePrintBatch::query()
                ->whereIn('status', [RunStatus::Completed, RunStatus::Failed])
                ->where('finished_at', '<', $cutoff)
                ->chunkById(200, function ($batches) use (&$count) {
                    foreach ($batches as $batch) {
                        if ($batch->storage_path !== null) {
                            Storage::disk('local')->delete($batch->storage_path);
                        }

                        $batch->delete();
                        $count++;
                    }
                });

            return $count;
        });

        $this->info("Pruned {$pruned} finance print batch(es).");

        return self::SUCCESS;
    }
}
