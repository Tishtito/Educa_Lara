<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Academics\Models\Grade;
use App\Domain\Academics\Models\SchoolClass;
use App\Domain\Academics\Models\Term;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Models\FeeCategory;
use App\Domain\Finance\Models\FeeStructure;
use App\Domain\Finance\Models\StudentOptionalFee;
use App\Domain\Tenancy\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FinanceFixture;
use Tests\Support\KeepsTenant;
use Tests\TestCase;

/** Preparing, approving, replacing and copying fee structures. */
class FeeStructuresTest extends TestCase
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

    /** @return array<string, mixed> */
    private function item(array $with = []): array
    {
        return $with + ['fee_category_id' => $this->tuition->id, 'term_id' => $this->terms[1]->id, 'amount' => 12500.5, 'due_on' => '2026-01-31'];
    }

    /** @return array<string, mixed> */
    private function body(array $with = []): array
    {
        return $with + [
            'academic_year_id' => $this->year->id, 'name' => 'Grade A 2026', 'targets' => [['grade_id' => $this->grade->id]], 'items' => [$this->item()],
        ];
    }

    /** @return array<string, mixed> the structure as the API shows it */
    private function draft(array $with = []): array
    {
        return $this->postJson('/api/finance/structures', $this->body($with))->assertCreated()->json('data');
    }

    private function submit(int $id): int
    {
        return $this->postJson("/api/finance/structures/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'submitted')->json('data.pending_approval_id');
    }

    private function approve(int $id): TestResponse
    {
        return $this->postJson('/api/finance/approvals/'.$this->submit($id).'/approve');
    }

    private function statusOf(int $id): string
    {
        return FeeStructure::query()->findOrFail($id)->status->value;
    }

    public function test_a_draft_is_saved_and_edited_keeping_its_items(): void
    {
        $draft = $this->draft(['items' => [
            $this->item(),
            $this->item(['fee_category_id' => $this->transport->id, 'amount' => '3000', 'description' => 'Bus', 'is_optional' => true, 'residence' => 'day']),
        ]]);

        $this->assertSame(['draft', 1, 15500.5, 2, 'Tuition'], [$draft['status'], $draft['version'], $draft['total'], $draft['items_count'], $draft['items'][0]['category_name']]);
        $this->assertSame([['grade_id' => $this->grade->id, 'class_id' => null, 'name' => $this->grade->name]], $draft['targets']);
        $this->assertSame([12500.5, '2026-01-31', 'income', false], [$draft['items'][0]['amount'], $draft['items'][0]['due_on'], $draft['items'][0]['kind'], $draft['items'][0]['is_optional']]);

        $bus = $draft['items'][1];
        $edited = $this->putJson("/api/finance/structures/{$draft['id']}", $this->body([
            'name' => 'Renamed', 'targets' => [['class_id' => $this->class->id]],
            'items' => [['amount' => 3500] + $bus, $this->item(['term_id' => $this->terms[2]->id, 'due_on' => '2026-05-31'])],
        ]))->assertOk()->json('data');

        $this->assertSame([$bus['id'], $bus['item_key'], 3500], [$edited['items'][0]['id'], $edited['items'][0]['item_key'], $edited['items'][0]['amount']]);
        $this->assertNotSame($draft['items'][0]['item_key'], $edited['items'][1]['item_key']);
        $this->assertSame(['Renamed', 2, 'Grade A Blue'], [$edited['name'], $edited['items_count'], $edited['targets'][0]['name']]);

        $this->getJson("/api/finance/structures?academic_year_id={$this->year->id}&status=draft")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.total', 16000.5);
        $this->getJson('/api/finance/structures?status=approved')->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson("/api/finance/structures/{$draft['id']}")->assertOk();
        $this->getJson("/api/finance/structures/{$draft['id']}")->assertNotFound();
    }

    public function test_bad_input_is_refused(): void
    {
        $otherYear = AcademicYear::factory()->create(['school_id' => $this->school->id, 'name' => '2027']);
        $otherTerm = Term::factory()->create(['school_id' => $this->school->id, 'academic_year_id' => $otherYear->id, 'term_number' => 1]);
        $inactive = $this->category('Old');
        $inactive->update(['is_active' => false]);
        $refused = fn (array $with, string $error) => $this->postJson('/api/finance/structures', $this->body($with))->assertUnprocessable()->assertJsonValidationErrors($error);

        $refused(['targets' => []], 'targets');
        $refused(['targets' => [['grade_id' => $this->grade->id, 'class_id' => $this->class->id]]], 'targets.0');
        $refused(['targets' => [[]]], 'targets.0');
        $refused(['targets' => [['grade_id' => $this->grade->id], ['grade_id' => $this->grade->id]]], 'targets.0.grade_id');
        $refused(['items' => [$this->item(['term_id' => $otherTerm->id])]], 'items.0.term_id');
        $refused(['items' => [$this->item(['fee_category_id' => $inactive->id])]], 'items.0.fee_category_id');
        $refused(['items' => [$this->item(['amount' => 0])]], 'items.0.amount');
        $refused(['items' => [$this->item(['amount' => 10.005])]], 'items.0.amount');
        $refused(['items' => [$this->item(['due_on' => '31/01/2026'])]], 'items.0.due_on');
        $refused(['items' => [$this->item(['item_key' => (string) Str::uuid()])]], 'items.0.item_key');
        $this->assertSame(0, FeeStructure::query()->count());

        // A key from another structure would carry its opted-in pupils over.
        $other = $this->draft();
        $mine = $this->draft(['name' => 'Mine']);
        $this->putJson("/api/finance/structures/{$mine['id']}", $this->body(['items' => [$this->item(['item_key' => $other['items'][0]['item_key']])]]))
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.item_key');
    }

    public function test_approval_freezes_a_structure(): void
    {
        $id = $this->draft()['id'];
        $approval = $this->submit($id);
        $this->putJson("/api/finance/structures/{$id}", $this->body())->assertConflict();
        $this->postJson("/api/finance/structures/{$id}/submit")->assertConflict();

        $this->getJson('/api/finance/approvals?status=pending&type=structure')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0', [
                'id' => $approval, 'type' => 'structure', 'subject_id' => $id, 'title' => 'Fee structure: Grade A 2026', 'amount' => 12500.5, 'reason' => null, 'status' => 'pending',
                'student' => null, 'requested_by' => $this->admin->name, 'requested_at' => FeeApproval::query()->sole()->created_at->toIso8601String(),
                'decided_by' => null, 'decided_at' => null, 'decision_note' => null,
            ]);
        $this->getJson('/api/finance/approvals?type=award')->assertOk()->assertJsonPath('meta.total', 0);

        $this->postJson("/api/finance/approvals/{$approval}/approve", ['note' => 'Agreed by the board'])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.decided_by', $this->admin->name)->assertJsonPath('data.decision_note', 'Agreed by the board');
        $this->getJson("/api/finance/structures/{$id}")->assertJsonPath('data.status', 'approved')->assertJsonPath('data.approved_by', $this->admin->name)->assertJsonPath('data.pending_approval_id', null);

        $this->postJson("/api/finance/approvals/{$approval}/approve")->assertConflict();
        $this->putJson("/api/finance/structures/{$id}", $this->body())->assertConflict();
        $this->deleteJson("/api/finance/structures/{$id}")->assertConflict();
        $this->postJson("/api/finance/structures/{$id}/submit")->assertConflict();
    }

    public function test_rejecting_needs_a_reason_and_returns_it_to_draft(): void
    {
        $id = $this->draft()['id'];
        $approval = $this->submit($id);

        $this->postJson("/api/finance/approvals/{$approval}/reject")->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/finance/approvals/{$approval}/reject", ['note' => 'Too high'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame('draft', $this->statusOf($id));
        $this->putJson("/api/finance/structures/{$id}", $this->body())->assertOk();
        $this->approve($id)->assertOk();
    }

    public function test_an_empty_draft_or_an_inactive_fee_type_cannot_be_submitted(): void
    {
        $empty = $this->draft(['items' => []])['id'];
        $this->postJson("/api/finance/structures/{$empty}/submit")->assertConflict();

        $id = $this->draft()['id'];
        $this->tuition->update(['is_active' => false]);
        $this->postJson("/api/finance/structures/{$id}/submit")->assertConflict();
        $this->assertSame(0, FeeApproval::query()->count());
    }

    public function test_a_new_version_keeps_item_keys_and_replaces_the_old_when_approved(): void
    {
        $first = $this->draft(['notes' => 'Board minute 4']);
        $this->postJson("/api/finance/structures/{$first['id']}/new-version")->assertConflict();
        $this->approve($first['id'])->assertOk();

        $second = $this->postJson("/api/finance/structures/{$first['id']}/new-version")->assertCreated()->json('data');
        $this->assertSame([2, $first['id'], 'draft', 'Board minute 4'], [$second['version'], $second['previous_id'], $second['status'], $second['notes']]);
        $this->assertSame($first['items'][0]['item_key'], $second['items'][0]['item_key']);
        $this->assertSame($first['targets'], $second['targets']);
        $this->postJson("/api/finance/structures/{$first['id']}/new-version")->assertConflict();

        $nextYear = AcademicYear::factory()->create(['school_id' => $this->school->id, 'name' => '2027']);
        $this->putJson("/api/finance/structures/{$second['id']}", $this->body(['academic_year_id' => $nextYear->id, 'items' => []]))->assertUnprocessable();

        $this->putJson("/api/finance/structures/{$second['id']}", $this->body(['items' => [['amount' => 13000] + $second['items'][0]]]))->assertOk();
        $this->assertSame('approved', $this->statusOf($first['id']));
        $this->approve($second['id'])->assertOk();
        $this->assertSame(['superseded', 'approved'], [$this->statusOf($first['id']), $this->statusOf($second['id'])]);
        $this->assertNotNull(FeeStructure::query()->find($first['id'])->superseded_at);
        $this->assertSame('12500.50', FeeStructure::query()->find($first['id'])->items()->sole()->amount);
        $this->postJson("/api/finance/structures/{$first['id']}/new-version")->assertConflict();
    }

    public function test_one_approved_structure_per_grade_or_class_and_a_class_may_have_its_own(): void
    {
        $this->approve($this->draft(['name' => 'Whole grade'])['id'])->assertOk();

        $clash = $this->draft(['name' => 'Again'])['id'];
        $message = $this->approve($clash)->assertConflict()->json('message');
        $this->assertStringContainsString('Whole grade', $message);
        $this->assertStringContainsString($this->grade->name, $message);
        $this->assertSame('submitted', $this->statusOf($clash));
        $this->assertSame('pending', FeeApproval::query()->where('subject_id', $clash)->sole()->status->value);

        $this->approve($this->draft(['name' => 'Blue only', 'targets' => [['class_id' => $this->class->id]]])['id'])->assertOk();
        $this->approve($this->draft(['name' => 'Blue again', 'targets' => [['class_id' => $this->class->id]]])['id'])->assertConflict();

        $other = Grade::query()->whereKeyNot($this->grade->id)->firstOrFail();
        $this->approve($this->draft(['name' => 'Another grade', 'targets' => [['grade_id' => $other->id]]])['id'])->assertOk();
        // Even a new version may not take over a target somebody else holds.
        $grade = FeeStructure::query()->where('name', 'Another grade')->sole();
        $v2 = $this->postJson("/api/finance/structures/{$grade->id}/new-version")->assertCreated()->json('data.id');
        $this->putJson("/api/finance/structures/{$v2}", $this->body(['targets' => [['grade_id' => $other->id], ['grade_id' => $this->grade->id]]]))->assertOk();
        $this->approve($v2)->assertConflict();
        $this->assertSame('approved', $grade->refresh()->status->value);
    }

    public function test_copying_to_another_year(): void
    {
        $draft = $this->draft(['items' => [$this->item(), $this->item(['term_id' => $this->terms[2]->id, 'due_on' => '2026-05-15'])]]);
        $year = AcademicYear::factory()->create(['school_id' => $this->school->id, 'name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $copy = fn (int $yearId) => $this->postJson("/api/finance/structures/{$draft['id']}/copy", ['academic_year_id' => $yearId, 'name' => 'Grade A 2027']);
        $one = Term::factory()->create(['school_id' => $this->school->id, 'academic_year_id' => $year->id, 'term_number' => 1]);

        $copy($this->year->id)->assertUnprocessable();
        $copy($year->id)->assertUnprocessable()->assertJsonValidationErrors('academic_year_id');   // no term 2 yet
        $two = Term::factory()->create(['school_id' => $this->school->id, 'academic_year_id' => $year->id, 'term_number' => 2]);

        $new = $copy($year->id)->assertCreated()->json('data');
        $this->assertSame(['Grade A 2027', $year->id, 'draft', 1, null], [$new['name'], $new['academic_year_id'], $new['status'], $new['version'], $new['previous_id']]);
        $this->assertSame([[$one->id, '2027-01-31'], [$two->id, '2027-05-15']], array_map(fn ($i) => [$i['term_id'], $i['due_on']], $new['items']));
        $this->assertSame([], array_intersect(array_column($draft['items'], 'item_key'), array_column($new['items'], 'item_key')));
    }

    public function test_copying_to_another_year_keeps_who_takes_the_optional_items(): void
    {
        $draft = $this->draft(['items' => [$this->item(), $this->item(['fee_category_id' => $this->transport->id, 'is_optional' => true])]]);
        $rider = $this->pupil();
        $year = AcademicYear::factory()->create(['school_id' => $this->school->id, 'name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        Term::factory()->create(['school_id' => $this->school->id, 'academic_year_id' => $year->id, 'term_number' => 1]);
        foreach ($draft['items'] as $item) {
            StudentOptionalFee::query()->create(['school_id' => $this->school->id, 'student_id' => $rider->id, 'item_key' => $item['item_key']]);
        }

        $new = $this->postJson("/api/finance/structures/{$draft['id']}/copy", ['academic_year_id' => $year->id, 'name' => 'Next'])->assertCreated()->json('data');
        $optional = collect($new['items'])->firstWhere('is_optional', true)['item_key'];
        $this->actingForSchool($this->school);
        $this->assertSame([$optional], StudentOptionalFee::query()->where('student_id', $rider->id)->whereIn('item_key', array_column($new['items'], 'item_key'))->pluck('item_key')->all());
    }

    public function test_another_schools_records_are_out_of_reach(): void
    {
        $other = School::factory()->create();
        [$structure, $class, $category, $year, $approval] = $this->tenancy()->asSchool($other, function () use ($other): array {
            $year = AcademicYear::factory()->create(['school_id' => $other->id]);
            $structure = FeeStructure::query()->create(['academic_year_id' => $year->id, 'name' => 'Theirs', 'status' => 'submitted']);

            return [
                $structure, SchoolClass::factory()->withoutStream()->create(['school_id' => $other->id, 'grade_id' => $this->grade->id]),
                FeeCategory::query()->create(['name' => 'Theirs', 'kind' => 'income']), $year,
                FeeApproval::query()->create(['subject_type' => 'structure', 'subject_id' => $structure->id, 'title' => 'Theirs']),
            ];
        });

        $this->getJson("/api/finance/structures/{$structure->id}")->assertNotFound();
        $this->postJson("/api/finance/structures/{$structure->id}/new-version")->assertNotFound();
        $this->postJson("/api/finance/approvals/{$approval->id}/approve")->assertNotFound();
        $this->getJson('/api/finance/approvals')->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson('/api/finance/structures', $this->body(['targets' => [['class_id' => $class->id]]]))->assertJsonValidationErrors('targets.0.class_id');
        $this->postJson('/api/finance/structures', $this->body(['items' => [$this->item(['fee_category_id' => $category->id])]]))->assertJsonValidationErrors('items.0.fee_category_id');
        $this->postJson('/api/finance/structures', $this->body(['academic_year_id' => $year->id]))->assertJsonValidationErrors('academic_year_id');
        $mine = $this->draft()['id'];
        $this->postJson("/api/finance/structures/{$mine}/copy", ['academic_year_id' => $year->id, 'name' => 'X'])->assertJsonValidationErrors('academic_year_id');
    }

    public function test_preparing_and_approving_are_separate_permissions(): void
    {
        $preparer = $this->staffWith('view_finance', 'manage_fee_structures');
        $approver = $this->staffWith('view_finance', 'approve_finance');

        $this->as($preparer);
        $approval = $this->submit($this->draft()['id']);
        $this->postJson("/api/finance/approvals/{$approval}/approve")->assertForbidden();
        $this->postJson("/api/finance/approvals/{$approval}/reject", ['note' => 'x'])->assertForbidden();

        $this->as($approver)->postJson('/api/finance/structures', $this->body())->assertForbidden();
        $this->postJson("/api/finance/approvals/{$approval}/approve")->assertOk()->assertJsonPath('data.requested_by', $preparer->name)->assertJsonPath('data.decided_by', $approver->name);
    }
}
