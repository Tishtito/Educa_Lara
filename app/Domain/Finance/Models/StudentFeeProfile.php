<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Finance\Enums\Residence;
use App\Domain\People\Models\Student;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Day or boarding, and category, for one pupil in one year. No row means day, no category. */
class StudentFeeProfile extends Model
{
    use BelongsToSchool;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'residence' => Residence::class,
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FeeStudentCategory::class, 'fee_student_category_id');
    }
}
