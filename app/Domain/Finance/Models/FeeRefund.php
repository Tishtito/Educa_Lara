<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Enums\RefundDestination;
use App\Domain\Finance\Enums\RefundSource;
use App\Domain\People\Models\Student;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money given back, or a deposit used for fees. Counts only once approved. */
class FeeRefund extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'source' => RefundSource::class,
            'destination' => RefundDestination::class,
            'status' => ApprovalStatus::class,
            'amount' => 'decimal:2',
            'refunded_on' => 'date',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(FeeSponsor::class, 'fee_sponsor_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(FeePayment::class, 'fee_payment_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FeeCategory::class, 'fee_category_id');
    }

    public function transferPayment(): BelongsTo
    {
        return $this->belongsTo(FeePayment::class, 'transfer_payment_id');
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
