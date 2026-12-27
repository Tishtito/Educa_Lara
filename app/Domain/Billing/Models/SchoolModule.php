<?php

declare(strict_types=1);

namespace App\Domain\Billing\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One optional add-on a school has, or had. Not tenant-scoped, like the rest of
 * billing: every query names its school_id.
 */
class SchoolModule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price_kes' => 'integer', 'enabled_at' => 'datetime', 'disabled_at' => 'datetime'];
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->whereNull('disabled_at');
    }
}
