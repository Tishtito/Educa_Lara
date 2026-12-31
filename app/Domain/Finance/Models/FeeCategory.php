<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** A kind of charge the school created itself; nothing is hardcoded. kind is frozen once billed. */
class FeeCategory extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'kind' => FeeKind::class,
            'is_active' => 'boolean',
        ];
    }
}
