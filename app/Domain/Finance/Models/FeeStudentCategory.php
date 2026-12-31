<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** A group of pupils charged differently, named by the school. */
class FeeStudentCategory extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
