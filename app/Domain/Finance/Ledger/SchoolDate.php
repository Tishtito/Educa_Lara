<?php

declare(strict_types=1);

namespace App\Domain\Finance\Ledger;

use App\Domain\Tenancy\TenantManager;
use Illuminate\Support\Carbon;

/** Today where the school is. Servers run in UTC, three hours behind Nairobi. */
final class SchoolDate
{
    public static function today(): string
    {
        return Carbon::now(app(TenantManager::class)->currentOrFail()->timezone ?: 'Africa/Nairobi')->toDateString();
    }
}
