<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Finance\Enums\StructureStatus;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What the pupils of some grades or classes are charged in a year. Approved versions are frozen; a change is a new version. */
class FeeStructure extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => StructureStatus::class,
            'version' => 'integer',
            'approved_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function previous(): BelongsTo
    {
        return $this->belongsTo(FeeStructure::class, 'previous_id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(FeeStructureTarget::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(FeeStructureItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
