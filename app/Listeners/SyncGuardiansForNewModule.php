<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Domain\Billing\Modules;
use App\Events\ModuleEnabled;
use App\Jobs\SyncGuardians;

/** A school that has just been given finance starts with its guardians read from its pupils. */
class SyncGuardiansForNewModule
{
    public function handle(ModuleEnabled $event): void
    {
        if ($event->module === Modules::FINANCE) {
            SyncGuardians::dispatch($event->schoolId);
        }
    }
}
