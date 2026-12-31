<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Setup\GuardianSync;
use App\Domain\Tenancy\Models\School;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Reads guardians from pupils' details: all of them when a school gets the finance module, some when pupils change. */
class SyncGuardians implements ShouldQueue
{
    use Queueable;

    /** Below database-long's retry_after (660 s). */
    public int $timeout = 600;

    public int $tries = 3;

    public array $backoff = [30, 120];

    /** @var list<int> A default, so a job queued before this property existed still runs. */
    public array $emailEdited = [];

    /**
     * @param  list<int>|null  $studentIds  null: every pupil
     * @param  list<int>  $emailEdited  those of them whose guardian email was just edited
     */
    public function __construct(
        public readonly int $schoolId,
        public readonly ?array $studentIds = null,
        array $emailEdited = [],
    ) {
        $this->emailEdited = $emailEdited;
        $this->onConnection(config('elimupass.queue.long_connection'));
        $this->onQueue('reports');
        $this->afterCommit();
    }

    public function handle(GuardianSync $sync, SchoolModules $modules, TenantManager $tenancy): void
    {
        $school = School::query()->find($this->schoolId);

        // The module may have been removed while this waited.
        if ($school === null || ! $modules->enabled($school, Modules::FINANCE)) {
            return;
        }

        $tenancy->asSchool($school, fn () => $sync->run($this->studentIds, $this->emailEdited));
    }
}
