<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FeeCategory;
use App\Domain\Finance\Models\FeeStructure;
use App\Domain\Finance\Models\FeeStructureItem;
use App\Domain\Finance\Models\FeeStudentCategory;
use App\Domain\Finance\Models\StudentFeeProfile;
use App\Domain\Finance\Models\StudentOptionalFee;
use App\Domain\People\Models\Student;
use App\Domain\Tenancy\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FinanceFixture;
use Tests\Support\KeepsTenant;
use Tests\TestCase;

/** Fee types, pupil categories, profiles and optional items. */
class FeeSetupTest extends TestCase
{
    use FinanceFixture;
    use KeepsTenant;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
        $this->as($this->admin);
    }

    /** Runs as another school and comes back. */
    private function elsewhere(callable $make): mixed
    {
        return $this->tenancy()->asSchool(School::factory()->create(), $make);
    }

    public function test_the_school_creates_its_own_fee_types(): void
    {
        $id = $this->postJson('/api/finance/fee-categories', ['name' => 'Swimming', 'kind' => 'income'])
            ->assertCreated()->assertJsonPath('data.sort_order', 4)->assertJsonPath('data.is_active', true)->assertJsonPath('data.in_use', false)->json('data.id');

        $this->patchJson("/api/finance/fee-categories/{$id}", ['is_active' => false, 'kind' => 'refundable_deposit'])
            ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.kind', 'refundable_deposit')->assertJsonPath('data.name', 'Swimming');

        $this->postJson('/api/finance/fee-categories', ['name' => 'swimming', 'kind' => 'income'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/finance/fee-categories', ['name' => 'X', 'kind' => 'gift'])->assertUnprocessable()->assertJsonValidationErrors('kind');

        $this->deleteJson("/api/finance/fee-categories/{$id}")->assertOk();
        $this->getJson('/api/finance/fee-categories')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.name', 'Tuition');
    }

    public function test_a_billed_type_keeps_its_kind_and_cannot_be_deleted(): void
    {
        $this->charge($this->pupil(), [[$this->tuition, 1000, '2026-01-31']]);
        $url = "/api/finance/fee-categories/{$this->tuition->id}";

        $this->patchJson($url, ['kind' => 'refundable_deposit'])->assertConflict();
        $this->patchJson($url, ['kind' => 'income', 'name' => 'Tuition fee'])->assertOk()->assertJsonPath('data.in_use', true);
        $this->deleteJson($url)->assertConflict();
        $this->assertModelExists($this->tuition);
    }

    public function test_the_suggested_types_are_ordinary_rows_and_skip_names_already_there(): void
    {
        $this->patchJson("/api/finance/fee-categories/{$this->transport->id}", ['name' => 'transport FEES'])->assertOk();

        // Caution money and transport fees exist already.
        $this->postJson('/api/finance/fee-categories/starter')->assertOk()->assertExactJson(['success' => true, 'data' => ['added' => 10]]);
        $this->postJson('/api/finance/fee-categories/starter')->assertOk()->assertJsonPath('data.added', 0);

        $added = FeeCategory::query()->where('name', 'Educational tours')->firstOrFail();
        $this->assertNotNull($added->description);
        $this->deleteJson("/api/finance/fee-categories/{$added->id}")->assertOk();

        FeeCategory::query()->delete();
        $this->postJson('/api/finance/fee-categories/starter')->assertJsonPath('data.added', 12);
        $this->assertSame(['Caution money'], FeeCategory::query()->where('kind', 'refundable_deposit')->pluck('name')->all());
    }

    public function test_pupil_categories(): void
    {
        $id = $this->postJson('/api/finance/student-categories', ['name' => 'Staff children'])->assertCreated()->assertJsonPath('data.in_use', false)->json('data.id');
        $this->postJson('/api/finance/student-categories', ['name' => 'Staff children'])->assertUnprocessable();
        $this->patchJson("/api/finance/student-categories/{$id}", ['description' => 'Half fees'])->assertOk()->assertJsonPath('data.description', 'Half fees');

        StudentFeeProfile::query()->create(['student_id' => $this->pupil()->id, 'academic_year_id' => $this->year->id, 'fee_student_category_id' => $id]);
        $this->getJson('/api/finance/student-categories')->assertOk()->assertJsonPath('data.0.in_use', true);
        $this->deleteJson("/api/finance/student-categories/{$id}")->assertConflict();

        StudentFeeProfile::query()->delete();
        $this->deleteJson("/api/finance/student-categories/{$id}")->assertOk();
    }

    public function test_profiles_default_to_day_and_are_set_per_year(): void
    {
        [$amani, $brian] = [$this->pupil('Amani'), $this->pupil('Brian')];
        $this->pupil('Other', $this->makeClass('Grade A Red'));
        $category = FeeStudentCategory::query()->create(['name' => 'Orphans']);
        $url = "/api/finance/profiles?academic_year_id={$this->year->id}";

        $this->getJson("{$url}&class_id={$this->class->id}")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0', [
                'student' => ['id' => $amani->id, 'full_name' => 'Amani Test', 'assessment_no' => $amani->assessment_no, 'class_name' => 'Grade A Blue'],
                'residence' => 'day', 'fee_student_category_id' => null, 'is_set' => false, 'inherited_from' => null, 'has_left' => false,
            ]);

        $this->putJson('/api/finance/profiles', ['academic_year_id' => $this->year->id, 'rows' => [
            ['student_id' => $brian->id, 'residence' => 'boarding', 'fee_student_category_id' => $category->id],
        ]])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.residence', 'boarding');

        $this->getJson($url)->assertJsonCount(3, 'data')->assertJsonPath('data.1.fee_student_category_id', $category->id)->assertJsonPath('data.1.is_set', true);
        $this->assertSame($this->admin->id, StudentFeeProfile::query()->sole()->updated_by);
    }

    public function test_profiles_refuse_another_schools_records(): void
    {
        $mine = $this->pupil();
        $theirs = $this->elsewhere(fn () => FeeStudentCategory::query()->create(['name' => 'Theirs']));
        $stranger = $this->elsewhere(fn () => Student::factory()->create(['school_id' => $this->tenancy()->id()]));
        $put = fn (array $row) => $this->putJson('/api/finance/profiles', ['academic_year_id' => $this->year->id, 'rows' => [$row]]);

        $put(['student_id' => $mine->id, 'residence' => 'day', 'fee_student_category_id' => $theirs->id])->assertJsonValidationErrors('rows.0.fee_student_category_id');
        $put(['student_id' => $stranger->id, 'residence' => 'day'])->assertJsonValidationErrors('rows.0.student_id');
        $put(['student_id' => $mine->id, 'residence' => 'hostel'])->assertJsonValidationErrors('rows.0.residence');
        $this->assertSame(0, StudentFeeProfile::query()->count());
    }

    public function test_optional_items_are_exactly_the_chosen_pupils_of_the_class(): void
    {
        $red = $this->makeClass('Grade A Red');
        [$amani, $brian, $other] = [$this->pupil('Amani'), $this->pupil('Brian'), $this->pupil('Other', $red)];
        $bus = $this->approvedOptional(['grade_id' => $this->grade->id]);
        StudentOptionalFee::query()->create(['student_id' => $other->id, 'item_key' => $bus->item_key]);
        $put = fn (array $ids, ?string $key = null) => $this->putJson('/api/finance/optional-items/'.($key ?? $bus->item_key), [
            'class_id' => $this->class->id, 'academic_year_id' => $this->year->id, 'student_ids' => $ids,
        ]);

        $put([$amani->id, $brian->id])->assertOk();
        $put([$brian->id])->assertOk();

        $this->getJson("/api/finance/optional-items?academic_year_id={$this->year->id}&class_id={$this->class->id}")->assertOk()
            ->assertJsonPath('data.items', [[
                'item_key' => $bus->item_key, 'category_name' => 'Transport', 'description' => 'Bus', 'term_id' => $this->terms[1]->id, 'term_name' => 'Term 1', 'amount' => 3000,
            ]])
            ->assertJsonPath('data.students.0.item_keys', [])->assertJsonPath('data.students.1.item_keys', [$bus->item_key]);

        // The other class shares the structure and is untouched.
        $this->assertTrue(StudentOptionalFee::query()->where('student_id', $other->id)->exists());
        $put([$other->id])->assertUnprocessable()->assertJsonValidationErrors('student_ids');
        $put([], (string) Str::uuid())->assertNotFound();
    }

    public function test_optional_items_come_from_the_class_structure_before_the_grades(): void
    {
        $this->approvedOptional(['grade_id' => $this->grade->id]);
        $own = $this->approvedOptional(['class_id' => $this->class->id]);

        $this->getJson("/api/finance/optional-items?academic_year_id={$this->year->id}&class_id={$this->class->id}")
            ->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.item_key', $own->item_key);
    }

    /** @param  array<string, int>  $target */
    private function approvedOptional(array $target): FeeStructureItem
    {
        $structure = FeeStructure::query()->create(['academic_year_id' => $this->year->id, 'name' => 'Fees', 'status' => 'approved']);
        $structure->targets()->create($target + ['school_id' => $this->school->id]);
        $item = ['school_id' => $this->school->id, 'term_id' => $this->terms[1]->id, 'due_on' => '2026-01-31'];
        $structure->items()->create($item + ['item_key' => Str::uuid(), 'fee_category_id' => $this->tuition->id, 'amount' => 9000]);

        return $structure->items()->create($item + ['item_key' => (string) Str::uuid(), 'fee_category_id' => $this->transport->id, 'description' => 'Bus', 'amount' => 3000, 'is_optional' => true]);
    }

    public function test_another_schools_rows_are_not_found(): void
    {
        $category = $this->elsewhere(fn () => FeeCategory::query()->create(['name' => 'Theirs', 'kind' => 'income']));
        $group = $this->elsewhere(fn () => FeeStudentCategory::query()->create(['name' => 'Theirs']));

        $this->patchJson("/api/finance/fee-categories/{$category->id}", ['name' => 'Mine'])->assertNotFound();
        $this->deleteJson("/api/finance/fee-categories/{$category->id}")->assertNotFound();
        $this->deleteJson("/api/finance/student-categories/{$group->id}")->assertNotFound();
        $this->postJson('/api/finance/fee-categories', ['name' => 'Theirs', 'kind' => 'income'])->assertCreated();
    }

    public function test_reading_and_changing_need_their_own_permissions(): void
    {
        $viewer = $this->staffWith('view_finance');
        $setup = $this->staffWith('manage_fee_setup');

        $this->as($viewer)->getJson('/api/finance/fee-categories')->assertOk();
        $this->postJson('/api/finance/fee-categories', ['name' => 'X', 'kind' => 'income'])->assertForbidden();
        $this->postJson('/api/finance/fee-categories/starter')->assertForbidden();
        $this->putJson('/api/finance/profiles', [])->assertForbidden();
        $this->postJson('/api/finance/structures', [])->assertForbidden();

        $this->as($setup)->postJson('/api/finance/fee-categories', ['name' => 'X', 'kind' => 'income'])->assertCreated();
        $this->getJson('/api/finance/fee-categories')->assertForbidden();
        $this->postJson('/api/finance/structures', [])->assertForbidden();
    }
}
