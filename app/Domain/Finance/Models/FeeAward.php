<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Enums\AwardStatus;
use App\Domain\People\Models\Student;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One pupil's scholarship, bursary or discount. */
class FeeAward extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'status' => AwardStatus::class,
            'approved_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(FeeScheme::class, 'fee_scheme_id');
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(FeeSponsor::class, 'fee_sponsor_id');
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(Term::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(FeeCategory::class, 'fee_award_categories');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(FeeAwardApplication::class);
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
