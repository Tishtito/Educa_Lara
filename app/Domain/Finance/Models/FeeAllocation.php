<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Part of a split put to a charge, a sponsored amount or a refund. Undone with reversed_on, never deleted. */
class FeeAllocation extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'allocated_on' => 'date',
            'reversed_on' => 'date',
        ];
    }

    public function split(): BelongsTo
    {
        return $this->belongsTo(FeePaymentSplit::class, 'fee_payment_split_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(FeeDocumentLine::class, 'fee_document_line_id');
    }

    public function awardApplication(): BelongsTo
    {
        return $this->belongsTo(FeeAwardApplication::class, 'fee_award_application_id');
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(FeeRefund::class, 'fee_refund_id');
    }
}
