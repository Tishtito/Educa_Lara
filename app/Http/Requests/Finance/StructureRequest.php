<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\Domain\Finance\Enums\Residence;
use App\Domain\Tenancy\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Validator;

/** A whole fee structure, as the editor saves it. Guarded by the route's can:manage_fee_structures. */
class StructureRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'academic_year_id' => ['required', 'integer', $this->own('academic_years')],
            'name' => ['required', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:1000'],

            'targets' => ['required', 'array', 'list', 'max:100'],
            'targets.*' => ['array'],
            // Grades are the platform's, the same for every school; classes are the school's own.
            'targets.*.grade_id' => ['nullable', 'integer', 'distinct', Rule::exists('grades', 'id')],
            'targets.*.class_id' => ['nullable', 'integer', 'distinct', $this->own('classes')->whereNull('deleted_at')],

            // A draft may be saved before it has any charges; submitting needs one.
            'items' => ['present', 'array', 'list', 'max:300'],
            'items.*' => ['array'],
            // Whether the key belongs to this structure is checked under its lock (StructureService).
            'items.*.item_key' => ['nullable', 'uuid', 'distinct:ignore_case'],
            'items.*.fee_category_id' => ['required', 'integer', $this->own('fee_categories')->where('is_active', 1)],
            'items.*.term_id' => ['required', 'integer', $this->own('terms')->where('academic_year_id', $this->integer('academic_year_id'))],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
            'items.*.due_on' => ['required', 'date_format:Y-m-d'],
            'items.*.residence' => ['nullable', Rule::enum(Residence::class)],
            'items.*.fee_student_category_id' => ['nullable', 'integer', $this->own('fee_student_categories')],
            'items.*.is_optional' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.*.fee_category_id.exists' => 'Choose one of the school’s active fee types.',
            'items.*.term_id.exists' => 'That term is not in the chosen year.',
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ((array) $this->input('targets') as $i => $target) {
                if (is_array($target) && filled($target['grade_id'] ?? null) === filled($target['class_id'] ?? null)) {
                    $validator->errors()->add("targets.{$i}", 'Choose either a grade or a class.');
                }
            }
        }];
    }

    /** Rule::exists does not go through TenantScope. */
    private function own(string $table): Exists
    {
        return Rule::exists($table, 'id')->where('school_id', app(TenantManager::class)->currentOrFail()->id);
    }
}
