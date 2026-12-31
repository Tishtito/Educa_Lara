<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Academics\Models\Grade;
use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Enums\Residence;
use App\Domain\Finance\Enums\RunStatus;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeInvoiceRun;
use App\Domain\Finance\Models\FeePrintBatch;
use App\Domain\Finance\Models\FeeStudentCategory;
use App\Domain\Finance\Models\StudentFeeProfile;
use App\Domain\Finance\Models\StudentOptionalFee;
use App\Domain\Finance\Printing\InvoicePages;
use App\Domain\People\Models\Role;
use App\Domain\People\Models\StudentEnrolment;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Models\SchoolSetting;
use App\Jobs\IssueInvoices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BillingFixture;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** Invoice runs, documents and printing. */
class FeeInvoicingTest extends TestCase
{
    use BillingFixture;
    use FinanceFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    public function test_a_class_structure_beats_its_grades_and_pupils_without_one_are_listed(): void
    {
        $own = $this->makeClass('Grade A Green');
        $none = $this->makeClass('Grade B', Grade::query()->orderByDesc('ordinal')->firstOrFail());
        [$byGrade, $byClass, $left] = [$this->pupil('Amani'), $this->pupil('Baraka', $own), $this->pupil('Chege', $none)];
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 5000]]);
        $this->structure($own, [['category' => $this->tuition, 'amount' => 7000]]);

        $preview = $this->preview();
        $this->assertSame([2, 12000, 0], [$preview['to_invoice'], $preview['total'], $preview['already_invoiced']]);
        $this->assertSame([[$left->id, 'No approved fee structure for this class.']], array_map(fn ($p) => [$p['student']['id'], $p['reason']], $preview['problems']));
        $this->assertSame(0, FeeDocument::query()->count(), 'A preview writes nothing.');

        $this->invoiceRun()->assertStatus(202)->assertJsonPath('data.status', 'completed')->assertJsonPath('data.invoices_count', 2)
            ->assertJsonPath('data.total', 12000)->assertJsonPath('data.problems.0.student.id', $left->id);
        $this->assertSame([5000.0, 7000.0], [(float) $this->account($byGrade)['billed'], (float) $this->account($byClass)['billed']]);

        // Two structures for one class is the school's to sort out.
        $this->structure($none, [['category' => $this->tuition, 'amount' => 1]]);
        $this->structure($none, [['category' => $this->tuition, 'amount' => 2]]);
        $this->assertStringContainsString('More than one', $this->preview()['problems'][0]['reason']);
    }

    public function test_items_are_filtered_by_residence_category_option_and_term(): void
    {
        $category = FeeStudentCategory::query()->create(['school_id' => $this->school->id, 'name' => 'Staff child']);
        $structure = $this->structure($this->grade, [
            ['category' => $this->tuition, 'amount' => 1000],
            ['category' => $this->tuition, 'amount' => 20, 'residence' => 'day'],
            ['category' => $this->tuition, 'amount' => 300, 'residence' => 'boarding'],
            ['category' => $this->tuition, 'amount' => 4, 'fee_student_category_id' => $category->id],
            ['category' => $this->transport, 'amount' => 50000, 'is_optional' => true],
            ['category' => $this->tuition, 'amount' => 600000, 'term_id' => $this->terms[2]->id],
        ]);
        [$plain, $boarder, $rider] = [$this->pupil('Amani'), $this->pupil('Baraka'), $this->pupil('Chege')];
        StudentFeeProfile::query()->create(['school_id' => $this->school->id, 'student_id' => $boarder->id, 'academic_year_id' => $this->year->id, 'residence' => Residence::Boarding, 'fee_student_category_id' => $category->id]);
        StudentOptionalFee::query()->create(['school_id' => $this->school->id, 'student_id' => $rider->id, 'item_key' => $structure->items[4]->item_key]);

        $totals = collect($this->preview()['rows'])->pluck('total', 'student.id')->all();

        // The staff child's tuition stands in for the others, not beside them.
        $this->assertEquals([$plain->id => 1020, $boarder->id => 4, $rider->id => 51020], $totals);
    }

    public function test_a_new_year_keeps_boarding_and_category_until_changed_and_a_promoted_pupil_is_still_this_years(): void
    {
        $category = FeeStudentCategory::query()->create(['school_id' => $this->school->id, 'name' => 'Staff child']);
        [$boarder, $left] = [$this->pupil('Amani'), $this->pupil('Baraka')];
        $last = AcademicYear::factory()->create(['school_id' => $this->school->id, 'name' => '2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
        $next = AcademicYear::factory()->create(['school_id' => $this->school->id, 'name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $profile = fn (int $year, string $residence) => StudentFeeProfile::query()->create(['school_id' => $this->school->id, 'student_id' => $boarder->id, 'academic_year_id' => $year, 'residence' => $residence, 'fee_student_category_id' => $category->id]);
        $profile($last->id, 'boarding');
        $profile($next->id, 'day');   // a later year says nothing about this one
        $this->structure($this->grade, [['category' => $this->transport, 'amount' => 100], ['category' => $this->tuition, 'amount' => 900, 'residence' => 'boarding']]);

        StudentEnrolment::query()->where('student_id', $boarder->id)->update(['status' => 'promoted']);
        StudentEnrolment::query()->where('student_id', $left->id)->update(['status' => 'left']);
        $rows = $this->preview()['rows'];
        $this->assertSame([$boarder->id], array_column(array_column($rows, 'student'), 'id'));
        $this->assertEquals(1000, $rows[0]['total']);

        $list = fn (string $more = '') => $this->as($this->admin)->getJson("/api/finance/profiles?academic_year_id={$this->year->id}{$more}")->assertOk()->json('data');
        $this->assertSame([['boarding', $category->id, false, '2025']], array_map(fn ($r) => [$r['residence'], $r['fee_student_category_id'], $r['is_set'], $r['inherited_from']], $list()));
        $this->assertSame([false, true], array_column($list('&include_left=1'), 'has_left'));
    }

    public function test_running_again_invoices_only_new_pupils_and_leaves_no_gap(): void
    {
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 5000], ['category' => $this->transport, 'amount' => 500, 'due_on' => '2026-02-28']]);
        $amani = $this->pupil('Amani', guardian: $this->guardian('Mama Amani'));
        $this->pay(6000, [[$amani, 6000]]);
        $this->invoiceRun(['issued_on' => '2026-01-10'])->assertStatus(202);

        $invoice = FeeDocument::query()->with('lines')->sole();
        $this->assertSame(['INV-2026-00001', 'Mama Amani', 'Grade A Blue', '2026-01-10', "{$amani->id}:{$this->terms[1]->id}"],
            [$invoice->number, $invoice->guardian_name, $invoice->class_name, $invoice->issued_on->toDateString(), $invoice->invoice_key]);
        $this->assertSame(['2026-01-31', '2026-02-28'], $invoice->lines->map(fn ($l) => $l->due_on->toDateString())->all());
        $this->assertNotNull($invoice->lines[0]->item_key);
        $this->assertEquals([0, 500], [$this->account($amani)['outstanding'], $this->account($amani)['prepaid']], 'The prepayment pays the new invoice.');

        $before = $invoice->toArray();
        $this->pupil('Baraka');
        $this->invoiceRun()->assertJsonPath('data.invoices_count', 1)->assertJsonPath('data.skipped_count', 1);
        $this->invoiceRun()->assertJsonPath('data.invoices_count', 0)->assertJsonPath('data.skipped_count', 2);

        $this->assertSame($before, $invoice->fresh('lines')->toArray());
        $this->assertSame(['INV-2026-00001', 'INV-2026-00002'], FeeDocument::query()->orderBy('id')->pluck('number')->all());
        $this->assertSame([], $this->preview()['differences']);

        $this->as($this->admin)->getJson('/api/finance/invoice-runs')->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.term_name', 'Term 1');
    }

    public function test_a_run_retried_half_way_counts_its_own_invoices_and_two_runs_do_not_overlap(): void
    {
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 100]]);
        $this->pupil('Amani');
        Queue::fake();
        $id = $this->invoiceRun()->assertStatus(202)->assertJsonPath('data.status', 'queued')->json('data.id');
        Queue::assertPushed(IssueInvoices::class, fn (IssueInvoices $job) => $job->runId === $id && $job->timeout < 660 && $job->uniqueFor() > 0);
        $this->invoiceRun()->assertStatus(409);

        app()->call([new IssueInvoices($id), 'handle']);
        // As if the worker had died after the first pupil.
        FeeInvoiceRun::query()->findOrFail($id)->forceFill(['status' => RunStatus::Running, 'invoices_count' => 0])->save();
        $this->pupil('Baraka');
        app()->call([new IssueInvoices($id), 'handle']);

        $run = FeeInvoiceRun::query()->findOrFail($id);
        $this->assertSame([RunStatus::Completed, 2, 0, '200.00'], [$run->status, $run->invoices_count, $run->skipped_count, $run->total]);

        // A lost run does not block the term for ever, and does nothing if it wakes up.
        $lost = $this->invoiceRun()->assertStatus(202)->json('data.id');
        $this->travel(31)->minutes();
        $this->invoiceRun()->assertStatus(202);
        app()->call([new IssueInvoices($lost), 'handle']);
        $this->assertSame(RunStatus::Failed, FeeInvoiceRun::query()->findOrFail($lost)->status);

        (new IssueInvoices($id + 2))->failed(new \RuntimeException('Out of memory'));
        $this->assertSame('Out of memory', FeeInvoiceRun::query()->findOrFail($id + 2)->error);
    }

    public function test_a_run_stops_when_the_module_was_removed(): void
    {
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 100]]);
        $this->pupil();
        Queue::fake();
        $id = $this->invoiceRun()->json('data.id');
        app(SchoolModules::class)->set($this->school, Modules::FINANCE, false, null, null, 'Test');

        app()->call([new IssueInvoices($id), 'handle']);

        $this->assertSame([RunStatus::Failed, 0], [FeeInvoiceRun::query()->findOrFail($id)->status, FeeDocument::query()->count()]);
        $this->invoiceRun()->assertStatus(403)->assertJsonPath('module_required', 'finance');
    }

    public function test_scope_and_input(): void
    {
        $green = $this->makeClass('Grade A Green');
        $this->pupil('Amani');
        $this->pupil('Baraka', $green);
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 100]]);

        $this->assertSame(1, $this->preview(['class_ids' => [$green->id]])['to_invoice']);
        $this->assertSame(2, $this->preview(['grade_ids' => [$this->grade->id]])['to_invoice']);
        $this->invoiceRun(['issued_on' => '2026-03-16'])->assertStatus(422);

        $other = $this->financeSchool('Riverside');
        $theirs = $this->tenancy()->asSchool($other, fn () => AcademicYear::factory()->create(['school_id' => $other->id]));
        $this->invoiceRun(['academic_year_id' => $theirs->id])->assertStatus(422)->assertJsonValidationErrors(['academic_year_id', 'term_id']);
    }

    public function test_documents_are_listed_shown_and_printed(): void
    {
        SchoolSetting::query()->create(['school_id' => $this->school->id, 'key' => 'finance.settings', 'value' => ['payment_instructions' => "Paybill 123456\nAccount: assessment number"]]);
        $guardian = $this->guardian('Mama <b>Amani</b>');
        $student = $this->pupil('Amani', guardian: $guardian);
        $sibling = $this->pupil('Baraka', guardian: $guardian);
        $invoice = $this->charge($student, [[$this->tuition, 1000, '2026-01-31'], [$this->transport, 500, '2026-02-28']]);
        $this->charge($sibling, [[$this->tuition, 700, '2026-01-31']]);
        $this->pay(1200, [[$student, 1200]]);
        $note = $this->credit($invoice->lines[1], 100);

        $this->as($this->admin)->getJson("/api/finance/documents?type=invoice&student_id={$student->id}&q=INV-2026")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.total', 1500)->assertJsonPath('data.0.outstanding', 200)->assertJsonPath('data.0.student.class_name', 'Grade A Blue');
        $this->getJson("/api/finance/documents/{$invoice->id}")->assertOk()
            ->assertJsonPath('data.lines.0.paid', 1000)->assertJsonPath('data.lines.1.credited', 100)->assertJsonPath('data.lines.1.outstanding', 200);
        $this->getJson("/api/finance/documents/{$note->id}")->assertOk()
            ->assertJsonPath('data.outstanding', 0)->assertJsonPath('data.lines.0.against_line_id', $invoice->lines[1]->id)->assertJsonPath('data.related_document.number', $invoice->number);

        foreach (["documents/{$invoice->id}/pdf", "documents/{$note->id}/pdf", "guardians/{$guardian->id}/invoice/pdf?term_id={$this->terms[1]->id}"] as $path) {
            $pdf = $this->get("/api/finance/{$path}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
        }
        $this->getJson("/api/finance/guardians/{$guardian->id}/invoice/pdf?term_id={$this->terms[2]->id}")->assertStatus(409);
    }

    public function test_the_family_invoice_adds_up(): void
    {
        $guardian = $this->guardian();
        [$a, $b] = [$this->pupil('Amani', guardian: $guardian), $this->pupil('Baraka', guardian: $guardian)];
        $this->charge($a, [[$this->tuition, 1000, '2026-01-31']]);
        $this->charge($a, [[$this->transport, 50, '2026-01-31']], type: DocumentType::DebitNote);
        $this->charge($b, [[$this->tuition, 700, '2026-01-31']]);
        $this->pay(300, [[$b, 300]]);

        $page = app(InvoicePages::class)->guardian($guardian, $this->terms[1]);

        $this->assertSame([145000, 105000, 40000], [$page['due'], $page['pupils'][0]['due'], $page['pupils'][1]['due']]);
    }

    public function test_print_batches(): void
    {
        Storage::fake('local');
        $student = $this->pupil();
        $this->charge($student, [[$this->tuition, 1000, '2026-01-31']]);
        $params = ['term_id' => $this->terms[1]->id, 'class_id' => $this->class->id];

        $id = $this->as($this->admin)->postJson('/api/finance/print-batches', ['kind' => 'invoices', 'params' => $params])->assertStatus(202)
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.documents_count', 1)->json('data.id');
        $this->assertStringStartsWith('%PDF', $this->get("/api/finance/print-batches/{$id}/download")->assertOk()->streamedContent());

        $this->postJson('/api/finance/print-batches', ['kind' => 'invoices', 'params' => ['term_id' => $this->terms[2]->id]])->assertStatus(202)
            ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.documents_count', 0);
        $this->postJson('/api/finance/print-batches', ['kind' => 'statements', 'params' => ['class_id' => $this->class->id]])->assertStatus(422);
        $this->postJson('/api/finance/print-batches', ['kind' => 'notices', 'params' => ['guardian_ids' => [999999]]])->assertStatus(422);

        $path = FeePrintBatch::query()->findOrFail($id)->storage_path;
        $this->artisan('fees:prune-batches')->assertSuccessful();
        Storage::disk('local')->assertExists($path);
        $this->travel(8)->days();
        $this->artisan('fees:prune-batches')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, FeePrintBatch::query()->count());
    }

    public function test_permissions_and_other_schools(): void
    {
        $invoice = $this->charge($this->pupil(), [[$this->tuition, 1000, '2026-01-31']]);
        $viewer = $this->staffWith('view_finance');
        $batch = ['kind' => 'invoices', 'params' => ['term_id' => $this->terms[1]->id]];

        $this->as($viewer)->getJson('/api/finance/documents')->assertOk();
        foreach (['invoice-runs', 'invoice-runs/preview', 'invoice-runs/adjust', 'notes', 'opening-balances/import', 'schemes', 'sponsors', 'awards'] as $path) {
            $this->postJson("/api/finance/{$path}", [])->assertForbidden();
        }
        $this->postJson('/api/finance/print-batches', $batch)->assertForbidden();
        $this->as($this->staffWith('issue_fee_invoices'))->getJson('/api/finance/documents')->assertForbidden();
        $this->as($this->staffWith('view_finance', 'issue_fee_invoices'))->postJson('/api/finance/print-batches', $batch)->assertStatus(202);

        $other = $this->financeSchool('Riverside');
        $stranger = User::factory()->withRole(Role::SCHOOL_ADMIN)->create(['school_id' => $other->id]);
        $this->as($stranger)->getJson('/api/finance/documents')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson("/api/finance/documents/{$invoice->id}")->assertNotFound();
        $this->getJson("/api/finance/documents/{$invoice->id}/pdf")->assertNotFound();
        $this->getJson('/api/finance/print-batches/'.FeePrintBatch::query()->withoutGlobalScopes()->value('id').'/download')->assertNotFound();
    }
}
