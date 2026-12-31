<?php

declare(strict_types=1);

namespace App\Domain\Finance\Ledger;

use App\Domain\Finance\Models\FeeSequence;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Document numbers without gaps: INV-2026-00042. Must be called inside the
 * transaction that saves the document, so a failed save gives its number back.
 */
class NumberSequence
{
    public function __construct(private readonly TenantManager $tenancy) {}

    /** @param  string  $kind  INV, DN, CN, OB, RCT or RF */
    public function next(string $kind, string $date): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Take a document number inside the transaction that saves the document.');
        }

        $key = ['school_id' => $this->tenancy->currentOrFail()->id, 'kind' => $kind, 'year' => (int) substr($date, 0, 4)];

        // insertOrIgnore first: two first-ever documents must not both insert.
        FeeSequence::query()->insertOrIgnore($key + ['last' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $row = FeeSequence::query()->where($key)->lockForUpdate()->sole();
        $row->last++;
        $row->save();

        return sprintf('%s-%d-%05d', $kind, $key['year'], $row->last);
    }
}
