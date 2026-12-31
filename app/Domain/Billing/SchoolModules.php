<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Billing\Models\SchoolModule;
use App\Domain\Billing\Models\SubscriptionAdjustment;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Events\ModuleEnabled;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Which add-ons a school has. Only the platform superadmin changes them, and
 * every change is kept with who and why, like the rest of the subscription.
 *
 * Access changes at once; the price is only read when a cycle is bought, so it
 * changes from the next renewal and paid_until never moves. Removing a module
 * deletes nothing.
 */
class SchoolModules
{
    public function enabled(School|int $school, string $module): bool
    {
        return SchoolModule::query()->enabled()
            ->where('school_id', $school instanceof School ? $school->id : $school)
            ->where('module', $module)
            ->exists();
    }

    /**
     * The add-ons a school has now, as the apps see them.
     *
     * @return list<array{module: string, name: string, price_kes: ?int}>
     */
    public function for(School $school): array
    {
        $rows = $school->relationLoaded('modules') ? $school->modules : $school->modules()->get();

        return $rows->sortBy('module')->map(fn (SchoolModule $m) => [
            'module' => $m->module,
            'name' => Modules::NAMES[$m->module] ?? $m->module,
            'price_kes' => $m->price_kes,
        ])->values()->all();
    }

    /** Adds, re-prices or removes a module. A call that changes nothing records nothing. */
    public function set(School $school, string $module, bool $enabled, ?int $priceKes, ?User $by, string $reason): void
    {
        if (! isset(Modules::NAMES[$module])) {
            throw new InvalidArgumentException("Unknown module {$module}.");
        }

        DB::transaction(function () use ($school, $module, $enabled, $priceKes, $by, $reason): void {
            // Serialises two superadmins changing the same school.
            School::query()->whereKey($school->id)->lockForUpdate()->first();

            $row = SchoolModule::query()->firstOrNew(['school_id' => $school->id, 'module' => $module]);
            $was = $row->exists && $row->disabled_at === null;
            $before = ['module' => $module, 'enabled' => $was, 'module_price_kes' => $was ? $row->price_kes : null];

            if ($enabled === $was && (! $enabled || $row->price_kes === $priceKes)) {
                return;
            }

            if ($enabled) {
                $row->fill(['price_kes' => $priceKes, 'disabled_at' => null, 'enabled_at' => $was ? $row->enabled_at : now()]);
            } else {
                $row->disabled_at = now();
            }
            $row->save();

            SubscriptionAdjustment::query()->create([
                'school_id' => $school->id,
                'user_id' => $by?->id,
                'action' => SubscriptionAdjustment::MODULES,
                'before' => $before,
                'after' => ['module' => $module, 'enabled' => $enabled, 'module_price_kes' => $enabled ? $priceKes : null],
                'reason' => $reason,
            ]);

            if ($enabled && ! $was) {
                event(new ModuleEnabled($school->id, $module));
            }
        });

        $school->unsetRelation('modules');
    }
}
