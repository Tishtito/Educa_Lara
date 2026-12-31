<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Models\FeeNotice;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\People\Models\Student;
use App\Domain\People\Services\StudentImportService;
use App\Domain\Tenancy\Models\School;
use App\Jobs\SyncGuardians;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FinanceFixture;
use Tests\Support\KeepsTenant;
use Tests\TestCase;

/** Guardians read from pupils' details, and what people decide about them. */
class GuardiansTest extends TestCase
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

    /** A pupil with details typed before the school had finance, so nothing is linked yet. */
    private function typed(string $first, ?string $name, ?string $phone): Student
    {
        $student = $this->pupil($first);
        Student::query()->whereKey($student->id)->update(['guardian_name' => $name, 'guardian_phone' => $phone]);

        return $student->refresh();
    }

    /** @return array{created: int, linked: int, review: int} */
    private function sync(): array
    {
        return $this->postJson('/api/finance/guardians/sync')->assertOk()->json('data');
    }

    private function guardianOf(Student $student): ?Guardian
    {
        return GuardianLink::query()->where('student_id', $student->id)->where('is_primary', true)->first()?->guardian;
    }

    /** @return array<int, array<string, mixed>> everything the sync writes */
    private function snapshot(): array
    {
        return [Guardian::query()->orderBy('id')->get()->toArray(), GuardianLink::query()->orderBy('id')->get()->toArray()];
    }

    public function test_same_phone_and_name_is_one_guardian_and_running_again_changes_nothing(): void
    {
        $amani = $this->typed('Amani', 'Jane Wanjiru', '0712 345 678');
        $brian = $this->typed('Brian', ' jane  WANJIRU', '+254712345678');
        $this->typed('Nobody', null, null);
        $this->typed('Useless', null, 'none');

        $this->assertSame(['created' => 1, 'linked' => 2, 'review' => 0], $this->sync());
        $this->assertTrue($this->guardianOf($amani)->is($this->guardianOf($brian)));

        $before = $this->snapshot();
        $this->travel(1)->hours();
        $this->assertSame(['created' => 0, 'linked' => 0, 'review' => 0], $this->sync());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_one_phone_under_two_names_is_flagged_and_keep_survives_the_next_sync(): void
    {
        $jane = $this->typed('Amani', 'Jane Wanjiru', '0712345678');
        $this->typed('Brian', 'Peter Kamau', '0712345678');
        $this->assertSame(['created' => 2, 'linked' => 2, 'review' => 2], $this->sync());

        $this->getJson('/api/finance/guardians?needs_review=1')->assertOk()->assertJsonPath('meta.total', 2);
        // Keeping one answers the question for the pair.
        $this->postJson("/api/finance/guardians/{$this->guardianOf($jane)->id}/keep")->assertOk()->assertJsonPath('data.needs_review', false);
        $this->assertSame(['created' => 0, 'linked' => 0, 'review' => 0], $this->sync());

        // A third name on the phone is a new question.
        $this->typed('Cate', 'J. Wanjiru', '0712345678');
        $this->assertSame(3, $this->sync()['review']);
        $this->postJson("/api/finance/guardians/{$this->guardianOf($jane)->id}/keep")->assertOk();
        $this->assertSame(2, $this->sync()['review']);
    }

    public function test_without_a_usable_phone_a_name_alone_never_joins_two_pupils(): void
    {
        $amani = $this->typed('Amani', 'Jane Wanjiru', null);
        $brian = $this->typed('Brian', 'Jane Wanjiru', '12345');

        $this->assertSame(['created' => 2, 'linked' => 2, 'review' => 0], $this->sync());
        $this->assertFalse($this->guardianOf($amani)->is($this->guardianOf($brian)));
        $this->assertSame(['created' => 0, 'linked' => 0, 'review' => 0], $this->sync());
    }

    public function test_a_phone_with_no_name_is_kept_apart_and_flagged(): void
    {
        $amani = $this->typed('Amani', null, '0712345678');
        $this->typed('Brian', '', '0712345678');

        $this->assertSame(['created' => 2, 'linked' => 2, 'review' => 2], $this->sync());
        $this->assertSame('Parent of Amani Test', $this->guardianOf($amani)->name);
        $this->assertSame(0, $this->sync()['created']);
    }

    public function test_a_pupil_linked_by_a_person_is_left_alone(): void
    {
        $student = $this->typed('Amani', 'Jane Wanjiru', '0712345678');
        $aunt = $this->guardian('Aunt Rose', '0722000000');
        $this->postJson("/api/finance/guardians/{$aunt->id}/students", ['student_id' => $student->id, 'relationship' => 'Aunt'])
            ->assertOk()->assertJsonPath('data.students.0', [
                'id' => $student->id, 'full_name' => 'Amani Test', 'assessment_no' => $student->assessment_no, 'class_name' => 'Grade A Blue', 'relationship' => 'Aunt', 'is_primary' => true,
            ]);

        $this->assertSame(['created' => 0, 'linked' => 0, 'review' => 0], $this->sync());
        $student->update(['guardian_name' => 'Somebody Else']);
        $this->assertTrue($this->guardianOf($student)->is($aunt));
    }

    public function test_links_follow_a_pupils_details(): void
    {
        $student = $this->pupil();
        $student->update(['guardian_name' => 'Jane Wanjru', 'guardian_phone' => '0712345678']);
        $typo = $this->guardianOf($student);
        $this->assertSame('Jane Wanjru', $typo->name);

        // A corrected spelling leaves nothing behind.
        $student->update(['guardian_name' => 'Jane Wanjiru']);
        $jane = $this->guardianOf($student);
        $this->assertSame('Jane Wanjiru', $jane->name);
        $this->assertFalse($jane->needs_review);
        $this->assertModelMissing($typo);

        // A new number is the same person, who keeps their record.
        $student->update(['guardian_phone' => '0799999999']);
        $this->assertSame([$jane->id, '254799999999'], [$this->guardianOf($student)->id, $this->guardianOf($student)->phone_norm]);

        // With invoices on record, a changed name leaves the old guardian there to be merged.
        $this->charge($student, [[$this->tuition, 1000, '2026-01-31']]);
        $student->update(['guardian_name' => 'Peter Kamau']);
        $this->assertSame('Peter Kamau', $this->guardianOf($student)->name);
        $this->assertTrue($jane->refresh()->needs_review);
    }

    public function test_one_sibling_changing_number_does_not_move_the_other(): void
    {
        [$amani, $brian] = [$this->typed('Amani', 'Jane', '0712345678'), $this->typed('Brian', 'Jane', '0712345678')];
        $this->sync();
        $amani->update(['guardian_phone' => '0799999999']);

        $this->assertSame('254799999999', $this->guardianOf($amani)->phone_norm);
        $this->assertSame('254712345678', $this->guardianOf($brian)->phone_norm);
    }

    public function test_many_new_pupils_queue_one_job_and_only_with_the_module(): void
    {
        Queue::fake();
        $rows = [
            ['assessment_no' => 'S1', 'name' => 'Amani Test', 'class' => $this->class->name, 'guardian_name' => 'Jane', 'guardian_phone' => '0712345678'],
            ['assessment_no' => 'S2', 'name' => 'Brian Test', 'class' => $this->class->name, 'guardian_name' => 'Jane', 'guardian_phone' => '0712345678'],
        ];
        $this->assertTrue(app(StudentImportService::class)->import($this->school->id, $this->year->id, $rows, false)['committed']);
        Queue::assertPushedTimes(SyncGuardians::class, 1);
        Queue::assertPushed(SyncGuardians::class, fn (SyncGuardians $job) => count($job->studentIds) === 2 && $job->queue === 'reports');

        // A change that has nothing to do with guardians, and one that is undone.
        Student::query()->firstOrFail()->update(['first_name' => 'Amina']);
        try {
            DB::transaction(function (): void {
                Student::query()->firstOrFail()->update(['guardian_name' => 'Undone']);
                throw new \RuntimeException('undo');
            });
        } catch (\RuntimeException) {
        }

        app(SchoolModules::class)->set($this->school, Modules::FINANCE, false, null, null, 'Test');
        Student::query()->firstOrFail()->update(['guardian_name' => 'Janet']);
        Queue::assertPushedTimes(SyncGuardians::class, 1);
    }

    public function test_getting_the_module_reads_the_guardians_of_that_school_only(): void
    {
        $school = School::factory()->create();
        $student = Student::factory()->create(['school_id' => $school->id, 'guardian_name' => 'Jane', 'guardian_phone' => '0712345678']);
        $this->typed('Amani', 'Jane', '0712345678');
        $this->assertSame(0, Guardian::query()->acrossTenants()->count());

        app(SchoolModules::class)->set($school, Modules::FINANCE, true, null, null, 'Test');

        $guardian = Guardian::query()->acrossTenants()->sole();
        $this->assertSame($school->id, $guardian->school_id);
        $this->assertSame($student->id, GuardianLink::query()->acrossTenants()->sole()->student_id);
        $this->assertSame($this->school->id, $this->tenancy()->id());
    }

    public function test_guardians_are_created_searched_and_edited(): void
    {
        $id = $this->postJson('/api/finance/guardians', ['name' => 'Jane Wanjiru', 'phone' => '0712 345 678', 'email' => 'jane@example.test'])
            ->assertCreated()->assertExactJson(['success' => true, 'data' => [
                'id' => Guardian::query()->sole()->id, 'name' => 'Jane Wanjiru', 'phone' => '0712 345 678', 'email' => 'jane@example.test', 'needs_review' => false, 'students' => [],
            ]])->json('data.id');
        $this->guardian('Peter Kamau', '0722000000');
        $this->pupil('Zawadi', guardian: Guardian::query()->find($id));

        foreach (['wanjiru', '+254712345678', 'jane@', 'Zawadi'] as $q) {
            $this->getJson('/api/finance/guardians?q='.urlencode($q))->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        }

        $this->postJson('/api/finance/guardians', ['name' => 'jane wanjiru', 'phone' => '254712345678'])->assertConflict();
        $this->postJson('/api/finance/guardians', ['phone' => '1', 'email' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email']);
        $this->patchJson("/api/finance/guardians/{$id}", ['email' => null])->assertOk()->assertJsonPath('data.email', null)->assertJsonPath('data.name', 'Jane Wanjiru');
        $this->getJson("/api/finance/guardians/{$id}")->assertOk()->assertJsonPath('data.students.0.full_name', 'Zawadi Test');
    }

    public function test_renaming_a_guardian_is_not_undone_by_the_sync(): void
    {
        $student = $this->typed('Amani', 'J Wanjiru', '0712345678');
        $this->sync();
        $guardian = $this->guardianOf($student);
        $this->patchJson("/api/finance/guardians/{$guardian->id}", ['name' => 'Jane Wanjiru Kamau'])->assertOk();

        $this->assertSame(['created' => 0, 'linked' => 0, 'review' => 0], $this->sync());
        $this->assertSame('Jane Wanjiru Kamau', $this->guardianOf($student)->name);
    }

    public function test_a_pupil_has_one_primary_guardian(): void
    {
        $student = $this->pupil();
        [$jane, $peter] = [$this->guardian('Jane'), $this->guardian('Peter', '0722000000')];
        $add = fn (Guardian $g, array $data = []) => $this->postJson("/api/finance/guardians/{$g->id}/students", ['student_id' => $student->id] + $data)->assertOk();

        $add($jane, ['is_primary' => false]);   // the only one, so billed anyway
        $this->assertTrue($this->guardianOf($student)->is($jane));
        $add($peter);
        $this->assertTrue($this->guardianOf($student)->is($jane));
        $add($peter, ['is_primary' => true]);
        $this->assertSame([$peter->id], GuardianLink::query()->where('is_primary', true)->pluck('guardian_id')->all());

        $this->deleteJson("/api/finance/guardians/{$peter->id}/students/{$student->id}")->assertOk()->assertJsonPath('data.students', []);
        $this->assertTrue($this->guardianOf($student)->is($jane));
        $this->deleteJson("/api/finance/guardians/{$peter->id}/students/{$student->id}")->assertNotFound();
    }

    public function test_merging_moves_pupils_documents_and_payments_and_survives_the_sync(): void
    {
        $amani = $this->typed('Amani', 'Jane Wanjiru', '0712345678');
        $brian = $this->typed('Brian', 'J. Wanjiru', '0712345678');
        $this->sync();
        [$into, $from] = [$this->guardianOf($amani), $this->guardianOf($brian)];
        $from->update(['email' => 'jane@example.test']);
        $document = $this->charge($brian, [[$this->tuition, 1000, '2026-01-31']]);
        $payment = $this->pay(500, [[$brian, 500]]);
        $payment->update(['guardian_id' => $from->id]);
        FeeNotice::query()->create(['guardian_id' => $from->id, 'channel' => 'email', 'balance' => 500, 'as_of' => '2026-03-01']);

        $this->postJson("/api/finance/guardians/{$from->id}/merge", ['into_id' => $into->id])->assertOk()
            ->assertJsonPath('data.id', $into->id)->assertJsonPath('data.email', 'jane@example.test')
            ->assertJsonPath('data.needs_review', false)->assertJsonCount(2, 'data.students');

        $this->assertModelMissing($from);
        $this->assertSame([$into->id, 'J. Wanjiru'], [$document->refresh()->guardian_id, $document->guardian_name]);
        $this->assertSame($into->id, $payment->refresh()->guardian_id);
        $this->assertSame($into->id, FeeNotice::query()->sole()->guardian_id);
        $this->assertSame(['created' => 0, 'linked' => 0, 'review' => 0], $this->sync());
    }

    public function test_merging_two_guardians_of_one_pupil_leaves_one_primary_link(): void
    {
        $student = $this->pupil();
        [$jane, $peter] = [$this->guardian('Jane'), $this->guardian('Janet', '0722000000')];
        GuardianLink::query()->create(['guardian_id' => $jane->id, 'student_id' => $student->id, 'is_primary' => true, 'relationship' => 'Mother']);
        GuardianLink::query()->create(['guardian_id' => $peter->id, 'student_id' => $student->id, 'is_primary' => false]);

        $this->postJson("/api/finance/guardians/{$jane->id}/merge", ['into_id' => $jane->id])->assertUnprocessable();
        $this->postJson("/api/finance/guardians/{$jane->id}/merge", ['into_id' => $peter->id])->assertOk();
        $link = GuardianLink::query()->sole();
        $this->assertSame([$peter->id, true, 'Mother'], [$link->guardian_id, $link->is_primary, $link->relationship]);
    }

    /** @return array{0: Student, 1: Student, 2: Guardian} two of Jane's children and Jane */
    private function family(?string $email = null): array
    {
        [$amani, $brian] = [$this->typed('Amani', 'Jane', '0712345678'), $this->typed('Brian', 'Jane', '0712345678')];
        Student::query()->whereKey([$amani->id, $brian->id])->update(['guardian_email' => $email]);
        $this->sync();

        return [$amani->refresh(), $brian->refresh(), $this->guardianOf($amani)];
    }

    /** @param  array{0: Student, 1: Student, 2: Guardian}  $family */
    private function assertEmails(?string $expected, array $family): void
    {
        [$amani, $brian, $jane] = $family;
        $this->assertSame([$expected, $expected, $expected], [$amani->refresh()->guardian_email, $brian->refresh()->guardian_email, $jane->refresh()->email]);
    }

    public function test_an_email_edited_on_a_pupil_or_in_finance_reaches_the_whole_family(): void
    {
        $family = [$amani, $brian, $jane] = $this->family();

        $amani->update(['guardian_email' => 'jane@example.test']);
        $this->assertEmails('jane@example.test', $family);

        $this->patchJson("/api/finance/guardians/{$jane->id}", ['email' => 'finance@example.test'])->assertOk();
        $this->assertEmails('finance@example.test', $family);

        $brian->refresh()->update(['guardian_email' => null]);
        $this->assertEmails(null, $family);

        $amani->refresh()->update(['guardian_email' => 'jane@example.test']);
        $this->patchJson("/api/finance/guardians/{$jane->id}", ['email' => null])->assertOk();
        $this->assertEmails(null, $family);
        $this->sync();
        $this->assertEmails(null, $family);
    }

    public function test_a_guardian_renamed_in_finance_still_shares_the_email(): void
    {
        $family = [$amani, , $jane] = $this->family('jane@example.test');
        $this->patchJson("/api/finance/guardians/{$jane->id}", ['name' => 'Jane Wanjiru Kamau', 'email' => 'new@example.test'])->assertOk();
        $this->assertEmails('new@example.test', $family);

        $amani->refresh()->update(['guardian_email' => 'jane@example.test']);
        $this->assertEmails('jane@example.test', $family);
    }

    public function test_without_an_edit_the_sync_fills_blank_emails_and_overwrites_none(): void
    {
        [$amani, $brian, $cate] = array_map(fn (string $n) => $this->typed($n, 'Jane', '0712345678'), ['Amani', 'Brian', 'Cate']);
        Student::query()->whereKey($brian->id)->update(['guardian_email' => 'one@example.test']);
        Student::query()->whereKey($cate->id)->update(['guardian_email' => 'two@example.test']);

        $this->sync();
        $emails = fn () => Student::query()->orderBy('id')->pluck('guardian_email')->all();
        $this->assertSame(['one@example.test', 'one@example.test', 'two@example.test'], $emails());
        $this->assertSame('one@example.test', $this->guardianOf($amani)->email);

        // Changing something else about the guardian is not an edit of the email.
        $cate->refresh()->update(['guardian_name' => 'JANE']);
        $this->assertSame('one@example.test', $this->guardianOf($cate)->email);

        $before = [$this->snapshot(), Student::query()->orderBy('id')->get()->toArray()];
        $this->travel(1)->hours();
        $this->sync();
        $this->assertSame($before, [$this->snapshot(), Student::query()->orderBy('id')->get()->toArray()]);
    }

    public function test_somebody_else_linked_by_hand_does_not_share_the_email(): void
    {
        $student = $this->typed('Amani', 'Jane', '0712345678');
        $aunt = $this->guardian('Aunt Rose', '0722000000', 'rose@example.test');
        $this->postJson("/api/finance/guardians/{$aunt->id}/students", ['student_id' => $student->id])->assertOk();
        $this->assertNull($student->refresh()->guardian_email);

        $student->update(['guardian_email' => 'jane@example.test']);
        $this->assertSame('rose@example.test', $aunt->refresh()->email);
        $this->patchJson("/api/finance/guardians/{$aunt->id}", ['email' => 'aunt@example.test'])->assertOk();
        $this->assertSame('jane@example.test', $student->refresh()->guardian_email);
    }

    public function test_a_corrected_spelling_keeps_the_email_and_leaves_nobody_behind(): void
    {
        $student = $this->pupil();
        $student->update(['guardian_name' => 'Jane Wanjru', 'guardian_phone' => '0712345678', 'guardian_email' => 'jane@example.test']);
        $student->refresh()->update(['guardian_name' => 'Jane Wanjiru']);
        $this->assertSame(['Jane Wanjiru', 'jane@example.test'], [Guardian::query()->sole()->name, Guardian::query()->sole()->email]);

        // Both at once.
        $student->refresh()->update(['guardian_name' => 'Jane W. Wanjiru', 'guardian_email' => 'new@example.test']);
        $this->assertSame(['Jane W. Wanjiru', 'new@example.test'], [Guardian::query()->sole()->name, Guardian::query()->sole()->email]);

        // An address only Finance knew is not thrown away.
        Guardian::query()->sole()->update(['email' => 'only-finance@example.test']);
        $student->refresh()->update(['guardian_name' => 'Peter Kamau']);
        $this->assertSame(1, Guardian::query()->where('email', 'only-finance@example.test')->count());
    }

    public function test_merging_gives_every_pupil_the_kept_email(): void
    {
        [$amani, $brian] = [$this->typed('Amani', 'Jane', '0712345678'), $this->typed('Brian', 'J. Wanjiru', '0712345678')];
        Student::query()->whereKey($amani->id)->update(['guardian_email' => 'keep@example.test']);
        Student::query()->whereKey($brian->id)->update(['guardian_email' => 'drop@example.test']);
        $this->sync();
        [$into, $from] = [$this->guardianOf($amani), $this->guardianOf($brian)];

        $this->postJson("/api/finance/guardians/{$from->id}/merge", ['into_id' => $into->id])->assertOk();
        $this->assertEmails('keep@example.test', [$amani, $brian, $into]);
    }

    public function test_in_one_import_the_later_rows_email_wins_for_the_family(): void
    {
        $row = ['class' => $this->class->name, 'guardian_name' => 'Jane', 'guardian_phone' => '0712345678'];
        $rows = [
            $row + ['assessment_no' => 'S1', 'name' => 'Amani Test', 'guardian_email' => 'first@example.test'],
            $row + ['assessment_no' => 'S2', 'name' => 'Brian Test', 'guardian_email' => 'last@example.test'],
            $row + ['assessment_no' => 'S3', 'name' => 'Cate Test'],
        ];
        $this->assertTrue(app(StudentImportService::class)->import($this->school->id, $this->year->id, $rows, false)['committed']);

        $this->assertSame(['last@example.test'], Student::query()->pluck('guardian_email')->unique()->values()->all());
        $this->assertSame('last@example.test', Guardian::query()->sole()->email);
    }

    public function test_without_finance_an_email_is_kept_on_the_pupil_and_nothing_is_queued(): void
    {
        app(SchoolModules::class)->set($this->school, Modules::FINANCE, false, null, null, 'Test');
        Queue::fake();
        $student = $this->pupil();
        $student->update(['guardian_email' => 'jane@example.test']);

        Queue::assertNothingPushed();
        $this->assertSame('jane@example.test', $student->refresh()->guardian_email);
    }

    public function test_another_schools_guardians_and_pupils_are_out_of_reach(): void
    {
        $mine = $this->guardian();
        [$theirs, $pupil] = $this->tenancy()->asSchool($other = School::factory()->create(), fn () => [
            Guardian::query()->create(['name' => 'Theirs', 'phone' => '0712000001', 'phone_norm' => '254712000001']),
            Student::factory()->create(['school_id' => $other->id]),
        ]);

        $this->getJson("/api/finance/guardians/{$theirs->id}")->assertNotFound();
        $this->patchJson("/api/finance/guardians/{$theirs->id}", ['name' => 'X'])->assertNotFound();
        $this->postJson("/api/finance/guardians/{$theirs->id}/merge", ['into_id' => $mine->id])->assertNotFound();
        $this->postJson("/api/finance/guardians/{$mine->id}/merge", ['into_id' => $theirs->id])->assertUnprocessable();
        $this->postJson("/api/finance/guardians/{$mine->id}/students", ['student_id' => $pupil->id])->assertUnprocessable();
        $this->getJson('/api/finance/guardians')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_changing_guardians_needs_the_set_up_permission(): void
    {
        $guardian = $this->guardian();
        $this->as($this->staffWith('view_finance'))->getJson('/api/finance/guardians')->assertOk();
        $this->postJson('/api/finance/guardians/sync')->assertForbidden();
        $this->patchJson("/api/finance/guardians/{$guardian->id}", ['name' => 'X'])->assertForbidden();
        $this->postJson("/api/finance/guardians/{$guardian->id}/keep")->assertForbidden();
    }
}
