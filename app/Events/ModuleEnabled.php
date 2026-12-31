<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** A school was given an add-on (App\Domain\Billing\SchoolModules). Carries ids: listeners have no tenant. */
final class ModuleEnabled implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $schoolId,
        public readonly string $module,
    ) {}
}
