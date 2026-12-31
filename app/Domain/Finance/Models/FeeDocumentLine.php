<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\People\Models\Student;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One amount on a document. Positive; the document's type gives the sign. */
class FeeDocumentLine extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'due_on' => 'date',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(FeeDocument::class, 'fee_document_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FeeCategory::class, 'fee_category_id');
    }

    public function againstLine(): BelongsTo
    {
        return $this->belongsTo(FeeDocumentLine::class, 'against_line_id');
    }
}
