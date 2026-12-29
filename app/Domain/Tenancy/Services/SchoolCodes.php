<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Services;

use App\Domain\Tenancy\Models\School;

/**
 * School codes (`schools.slug`) for new schools: EP0001, EP0002, ... The code is
 * the Paybill account number, so it has to be easy to type on a phone and fit
 * the 12 characters Daraja allows an STK account reference. Schools created
 * before this, or by legacy:import, keep the code they were given.
 */
class SchoolCodes
{
    private const PREFIX = 'EP';

    /** Call it while holding SchoolProvisioning's lock, or two schools may be offered the same code. */
    public function next(): string
    {
        // Deleted schools count: reissuing a code would credit a late Paybill
        // payment for the old school to the new one.
        $highest = School::withTrashed()
            ->where('slug', 'like', self::PREFIX.'%')
            ->pluck('slug')
            ->map(fn (string $code) => preg_match('/^'.self::PREFIX.'(\d+)$/i', $code, $m) === 1 ? (int) $m[1] : 0)
            ->max() ?? 0;

        return self::PREFIX.str_pad((string) ($highest + 1), 4, '0', STR_PAD_LEFT);
    }
}
