<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\Funding;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** A kind of scholarship, bursary or discount the school created. */
class FeeScheme extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'funding' => Funding::class,
            'is_active' => 'boolean',
        ];
    }
}
