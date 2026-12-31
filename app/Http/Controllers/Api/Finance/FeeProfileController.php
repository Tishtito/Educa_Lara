<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Enums\Residence;
use App\Domain\Finance\Models\StudentFeeProfile;
use App\Domain\Finance\Setup\ClassPupils;
use App\Domain\Finance\Setup\StudentProfiles;
use App\Domain\Tenancy\TenantManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Day or boarding, and pupil category, per year. */
class FeeProfileController extends Controller
{
    public function __construct(
        private readonly ClassPupils $pupils,
        private readonly StudentProfiles $profiles,
        private readonly TenantManager $tenancy,
    ) {}

    /** GET /finance/profiles?academic_year_id=&class_id=&include_left=1 */
    public function index(Request $request): JsonResponse
    {
        $schoolId = $this->tenancy->currentOrFail()->id;
        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->where('school_id', $schoolId)],
            'class_id' => ['nullable', 'integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)],
        ]);
        $yearId = (int) $data['academic_year_id'];

        return $this->rows($yearId, $this->pupils->enrolled($yearId, isset($data['class_id']) ? (int) $data['class_id'] : null, $request->boolean('include_left')));
    }

    /** PUT /finance/profiles */
    public function update(Request $request): JsonResponse
    {
        $schoolId = $this->tenancy->currentOrFail()->id;
        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->where('school_id', $schoolId)],
            'rows' => ['required', 'array', 'list', 'max:2000'],
            'rows.*.student_id' => ['required', 'integer', 'distinct'],
            'rows.*.residence' => ['required', Rule::enum(Residence::class)],
            'rows.*.fee_student_category_id' => ['nullable', 'integer', Rule::exists('fee_student_categories', 'id')->where('school_id', $schoolId)],
        ]);
        $yearId = (int) $data['academic_year_id'];
        $enrolled = $this->pupils->enrolled($yearId);

        // One query for all rows, where an exists rule would run one per row.
        foreach ($data['rows'] as $i => $row) {
            if (! isset($enrolled[(int) $row['student_id']])) {
                throw ValidationException::withMessages(["rows.{$i}.student_id" => 'This pupil is not enrolled in that year.']);
            }
        }

        DB::transaction(function () use ($data, $schoolId, $yearId, $request): void {
            foreach ($data['rows'] as $row) {
                StudentFeeProfile::query()->updateOrCreate(
                    ['school_id' => $schoolId, 'student_id' => $row['student_id'], 'academic_year_id' => $yearId],
                    ['residence' => $row['residence'], 'fee_student_category_id' => $row['fee_student_category_id'] ?? null, 'updated_by' => $request->user()->id],
                );
            }
        });

        return $this->rows($yearId, array_intersect_key($enrolled, array_flip(array_column($data['rows'], 'student_id'))));
    }

    /** @param  array<int, array<string, mixed>>  $pupils */
    private function rows(int $yearId, array $pupils): JsonResponse
    {
        $profiles = $this->profiles->for($yearId, array_keys($pupils));
        $left = array_flip($this->pupils->left($yearId, array_keys($pupils)));

        return response()->json(['success' => true, 'data' => array_values(array_map(fn (array $pupil) => [
            'student' => $pupil,
            'residence' => $profiles[$pupil['id']]->residence->value,
            'fee_student_category_id' => $profiles[$pupil['id']]->category_id,
            'is_set' => $profiles[$pupil['id']]->is_set,
            'inherited_from' => $profiles[$pupil['id']]->inherited_from,
            'has_left' => isset($left[$pupil['id']]),
        ], $pupils))]);
    }
}
