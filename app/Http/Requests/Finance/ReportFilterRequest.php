<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\Domain\Tenancy\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The optional filters finance reports share, each this school's own. */
class ReportFilterRequest extends FormRequest
{
    public const FILTERS = ['academic_year_id', 'term_id', 'class_id', 'fee_category_id'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $schoolId = app(TenantManager::class)->currentOrFail()->id;
        // Rule::exists does not know about tenants (CLAUDE.md rule 4).
        $own = fn (string $table) => ['nullable', 'integer', Rule::exists($table, 'id')->where('school_id', $schoolId)];

        return [
            'academic_year_id' => $own('academic_years'),
            'term_id' => $own('terms'),
            'class_id' => $own('classes'),
            'fee_category_id' => $own('fee_categories'),
        ];
    }

    public function id(string $filter): ?int
    {
        return $this->filled($filter) ? $this->integer($filter) : null;
    }
}
