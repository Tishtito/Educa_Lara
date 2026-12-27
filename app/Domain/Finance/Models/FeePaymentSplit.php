<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\People\Models\Student;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One pupil's (or sponsor's) share of a payment. */
class FeePaymentSplit extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'split_on' => 'date',
            'reversed_on' => 'date',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(FeePayment::class, 'fee_payment_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(FeeSponsor::class, 'fee_sponsor_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(FeeAllocation::class);
    }
}
