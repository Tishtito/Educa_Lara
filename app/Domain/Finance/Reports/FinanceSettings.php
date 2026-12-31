<?php

declare(strict_types=1);

namespace App\Domain\Finance\Reports;

use App\Domain\Tenancy\Models\SchoolSetting;
use App\Domain\Tenancy\TenantManager;

/**
 * The current school's finance settings. SchoolSetting is not tenant-scoped, so
 * both queries name the school.
 */
class FinanceSettings
{
    private const KEY = 'finance.settings';

    public function __construct(private readonly TenantManager $tenancy) {}

    /** @return array{payment_instructions: ?string, reminders: array{enabled: bool, days_before: int, every_days_after: int}} */
    public function get(): array
    {
        $saved = SchoolSetting::query()->where('school_id', $this->tenancy->currentOrFail()->id)->where('key', self::KEY)->first()?->value ?? [];

        return [
            'payment_instructions' => $saved['payment_instructions'] ?? null,
            // Off until a school asks for it: parents must not hear from us by surprise.
            'reminders' => [
                'enabled' => (bool) ($saved['reminders']['enabled'] ?? false),
                'days_before' => (int) ($saved['reminders']['days_before'] ?? 3),
                'every_days_after' => max(1, (int) ($saved['reminders']['every_days_after'] ?? 7)),
            ],
        ];
    }

    /** @param  array<string, mixed>  $settings  validated, the shape of get() */
    public function save(array $settings): void
    {
        SchoolSetting::query()->updateOrCreate(
            ['school_id' => $this->tenancy->currentOrFail()->id, 'key' => self::KEY],
            ['value' => $settings],
        );
    }
}
