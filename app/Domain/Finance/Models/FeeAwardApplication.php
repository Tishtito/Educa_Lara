<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\People\Models\Student;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An award's amount on one charge. With a sponsor, that amount is owed by the sponsor instead of the family. */
class FeeAwardApplication extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'applied_on' => 'date',
            'reversed_on' => 'date',
        ];
    }

    public function award(): BelongsTo
    {
        return $this->belongsTo(FeeAward::class, 'fee_award_id');
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(FeeSponsor::class, 'fee_sponsor_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(FeeDocumentLine::class, 'fee_document_line_id');
    }
}
