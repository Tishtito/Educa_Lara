<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One change to a school's guardians at a time, so the sync cannot create a
 * second copy of somebody, or re-link a pupil a person is linking by hand.
 * A cache lock, not a row lock: locking the school's row would stop every other
 * insert for that school while the sync runs.
 */
class GuardianLock
{
    public function __construct(private readonly TenantManager $tenancy) {}

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public function run(callable $change): mixed
    {
        try {
            return Cache::lock('finance-guardians:'.$this->tenancy->currentOrFail()->id, 600)
                ->block(10, fn () => DB::transaction($change));
        } catch (LockTimeoutException) {
            throw new FinanceRuleViolation('Guardians are being updated from the pupils’ details. Try again in a minute.');
        }
    }
}
