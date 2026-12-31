<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Finance\Models\Guardian;

/**
 * Guardians who share a phone under different names: perhaps one person, perhaps
 * a couple. Only the school knows, so they are flagged and never merged.
 *
 * Flags are raised only when somebody NEW joins a phone number, and a flag left
 * alone on a number is dropped. That is how "not a duplicate" survives the next
 * sync without a record of every pair.
 */
class GuardianDuplicates
{
    /** For telling whether two names are the same: case and spaces do not count. */
    public static function nameKey(?string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', '', (string) $name) ?? '');
    }

    /** Somebody new has this phone. */
    public function flag(?string $phoneNorm): void
    {
        if ($phoneNorm !== null && Guardian::query()->where('phone_norm', $phoneNorm)->count() > 1) {
            Guardian::query()->where('phone_norm', $phoneNorm)->update(['needs_review' => true]);
        }
    }

    /** Somebody with this phone was kept, merged or moved: one flag left has nobody to be compared with. */
    public function settle(?string $phoneNorm): void
    {
        if ($phoneNorm === null) {
            return;
        }

        $flagged = Guardian::query()->where('phone_norm', $phoneNorm)->where('needs_review', true)->pluck('id');

        if ($flagged->count() === 1) {
            Guardian::query()->whereKey($flagged)->update(['needs_review' => false]);
        }
    }

    public function same(string $name, ?string $phoneNorm, ?int $exceptId = null): ?Guardian
    {
        if ($phoneNorm === null) {
            return null;
        }

        return Guardian::query()->where('phone_norm', $phoneNorm)->when($exceptId, fn ($q, int $id) => $q->whereKeyNot($id))->orderBy('id')->get()
            ->first(fn (Guardian $g) => self::nameKey($g->name) === self::nameKey($name));
    }
}
