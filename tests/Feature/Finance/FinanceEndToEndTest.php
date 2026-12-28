<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Models\StudentOptionalFee;
use App\Domain\Finance\Repositories\ArrearsRepository;
use App\Domain\People\Models\Role;
use App\Domain\People\Models\Student;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Concerns\BelongsToSchool;
use App\Domain\Tenancy\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FinanceFixture;
use Tests\Support\KeepsTenant;
use Tests\TestCase;

/**
 * A school's term through the real API only, crossing every area: set-up,
 * billing, payments and reports must agree on every pupil at every step.
 */
class FinanceEndToEndTest extends TestCase
{
    use FinanceFixture;
    use KeepsTenant;
    use RefreshDatabase;

    private Student $amani;

    private Student $baraka;

    private Student $cheche;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
        [$this->amani, $this->baraka, $this->cheche] = [$this->pupil('Amani'), $this->pupil('Baraka'), $this->pupil('Cheche')];
    }

    private function send(string $method, string $path, array $body = []): mixed
    {
        $response = $this->as($this->admin)->json($method, "/api/finance/{$path}", $body);
        $this->assertTrue($response->isSuccessful(), "{$method} {$path}: {$response->status()} ".substr((string) $response->getContent(), 0, 600));

        return $response->json('data');
    }

    /** Approves everything waiting, then checks the books. */
    private function approveAll(): void
    {
        foreach ($this->send('GET', 'approvals?status=pending') as $approval) {
            $this->send('POST', "approvals/{$approval['id']}/approve");
        }
        $this->assertBooksAgree();
    }

    private function balance(Student $student): float
    {
        return (float) $this->send('GET', "students/{$student->id}/account")['summary']['balance'];
    }

    /** Every report says the same as the ledger. */
    private function assertBooksAgree(): void
    {
        $outstanding = 0;
        foreach ([$this->amani, $this->baraka, $this->cheche] as $student) {
            $summary = app(StudentAccounts::class)->summary($student->id);
            $outstanding += $summary['outstanding'];
            $statement = $this->send('GET', "students/{$student->id}/statement?academic_year_id={$this->year->id}");
            $this->assertEquals(Money::json($summary['balance']), $statement['closing'], "{$student->first_name}'s statement");
        }

        foreach (ArrearsRepository::GROUPS as $group) {
            $arrears = $this->send('GET', "arrears?group_by={$group}");
            $this->assertEquals(Money::json($outstanding), $arrears['totals']['outstanding'], "Arrears by {$group}");
        }
    }

    public function test_a_term_from_fee_types_to_statements(): void
    {
        // Set-up: a structure with day/boarding, an optional item and a deposit.
        $boarding = $this->send('POST', 'fee-categories', ['name' => 'Boarding', 'kind' => 'income'])['id'];
        $term = $this->terms[1]->id;
        $structure = $this->send('POST', 'structures', [
            'academic_year_id' => $this->year->id, 'name' => 'Grade fees', 'targets' => [['grade_id' => $this->grade->id]],
            'items' => [
                ['fee_category_id' => $this->tuition->id, 'term_id' => $term, 'amount' => 10000, 'due_on' => '2026-01-31'],
                ['fee_category_id' => $boarding, 'term_id' => $term, 'amount' => 8000.50, 'due_on' => '2026-01-31', 'residence' => 'boarding'],
                ['fee_category_id' => $this->transport->id, 'term_id' => $term, 'amount' => 3000, 'due_on' => '2026-02-28', 'is_optional' => true],
                ['fee_category_id' => $this->caution->id, 'term_id' => $term, 'amount' => 2000, 'due_on' => '2026-03-31'],
            ],
        ]);
        $this->send('POST', "structures/{$structure['id']}/submit");
        $this->approveAll();
        $this->send('PUT', 'profiles', ['academic_year_id' => $this->year->id, 'rows' => [['student_id' => $this->baraka->id, 'residence' => 'boarding', 'fee_student_category_id' => null]]]);
        $transport = collect($this->send('GET', "structures/{$structure['id']}")['items'])->firstWhere('is_optional', true);
        $this->send('PUT', "optional-items/{$transport['item_key']}", ['class_id' => $this->class->id, 'academic_year_id' => $this->year->id, 'student_ids' => [$this->amani->id]]);
        $this->assertSame(1, StudentOptionalFee::query()->count());

        // Amani and Baraka are siblings.
        $parent = $this->send('POST', 'guardians', ['name' => 'Jane Test', 'phone' => '0712345678', 'email' => 'jane@example.test'])['id'];
        foreach ([$this->amani, $this->baraka] as $student) {
            $this->send('POST', "guardians/{$parent}/students", ['student_id' => $student->id, 'is_primary' => true]);
        }

        // Aid approved before the invoice: a bursary for Amani, a sponsor for Cheche.
        $bursary = $this->send('POST', 'schemes', ['name' => 'School bursary', 'funding' => 'school'])['id'];
        $scholarship = $this->send('POST', 'schemes', ['name' => 'County scholarship', 'funding' => 'sponsor'])['id'];
        $sponsor = $this->send('POST', 'sponsors', ['name' => 'The County'])['id'];
        $award = fn (Student $s, int $scheme, string $type, float $value, ?int $by = null) => $this->send('POST', 'awards', [
            'student_id' => $s->id, 'fee_scheme_id' => $scheme, 'fee_sponsor_id' => $by, 'academic_year_id' => $this->year->id, 'value_type' => $type, 'value' => $value, 'reason' => 'Agreed',
        ]);
        $award($this->amani, $bursary, 'percent', 10);
        $award($this->cheche, $scholarship, 'fixed', 6000, $sponsor);
        $this->approveAll();

        // Invoice the school.
        $scope = ['academic_year_id' => $this->year->id, 'term_id' => $term];
        $preview = $this->send('POST', 'invoice-runs/preview', $scope);
        $this->assertSame([3, []], [$preview['to_invoice'], $preview['problems']]);
        $run = $this->send('POST', 'invoice-runs', $scope);
        $this->assertSame(['completed', 3], [$this->send('GET', "invoice-runs/{$run['id']}")['status'], FeeDocument::query()->count()]);
        // Amani 10,000 + 3,000 - 10% + 2,000 deposit; Baraka boards; Cheche's sponsor owes 6,000.
        $this->assertSame([13700.0, 20000.5, 6000.0], [$this->balance($this->amani), $this->balance($this->baraka), $this->balance($this->cheche)]);
        $this->assertBooksAgree();

        // One payment for two pupils, overpaying Amani, with 500 nobody claims.
        $payment = $this->send('POST', 'payments', [
            'payer_type' => 'guardian', 'guardian_id' => $parent, 'method' => 'mpesa', 'reference' => 'SAB123XYZ', 'amount' => 25500, 'received_on' => '2026-03-02',
            'splits' => [['student_id' => $this->amani->id, 'amount' => 15000], ['student_id' => $this->baraka->id, 'amount' => 10000]],
        ]);
        $this->assertSame([-1300.0, 10000.5], [$this->balance($this->amani), $this->balance($this->baraka)]);
        $this->assertEquals(500, $this->send('GET', "payments/{$payment['id']}")['unidentified'] ?? null);
        $this->assertBooksAgree();
        $this->send('POST', "payments/{$payment['id']}/splits", ['splits' => [['student_id' => $this->baraka->id, 'amount' => 500]]]);
        $this->assertSame(9500.5, $this->balance($this->baraka));

        // The sponsor pays part of what it owes.
        $this->send('POST', 'payments', ['payer_type' => 'sponsor', 'fee_sponsor_id' => $sponsor, 'method' => 'bank', 'reference' => 'EFT-1', 'amount' => 4000, 'received_on' => '2026-03-03', 'sponsor_allocations' => []]);
        $this->assertEquals([6000, 4000, 2000], array_values(array_intersect_key($this->send('GET', "sponsors/{$sponsor}"), array_flip(['owed', 'paid', 'balance']))));
        $this->assertBooksAgree();

        // A credit note, a refund of the overpayment, a deposit used, and a reversal.
        $line = collect($this->send('GET', "students/{$this->baraka->id}/account")['open_lines'])->first();
        $this->send('POST', 'notes', ['type' => 'credit_note', 'student_id' => $this->baraka->id, 'term_id' => $term, 'reason' => 'Arrived late', 'lines' => [['against_line_id' => $line['line_id'], 'amount' => 1500.5]]]);
        $this->send('POST', 'refunds', ['source' => 'prepayment', 'destination' => 'paid_out', 'student_id' => $this->amani->id, 'amount' => 300, 'method' => 'cash', 'reason' => 'Overpaid']);
        $this->approveAll();
        $this->assertSame([-1000.0, 8000.0], [$this->balance($this->amani), $this->balance($this->baraka)]);

        $cash = $this->send('POST', 'payments', ['payer_type' => 'other', 'payer_name' => 'An uncle', 'method' => 'cash', 'amount' => 6000, 'received_on' => '2026-03-10', 'splits' => [['student_id' => $this->cheche->id, 'amount' => 6000]]]);
        $this->assertSame(0.0, $this->balance($this->cheche));
        $this->send('POST', "payments/{$cash['id']}/reversal", ['reason' => 'Recorded twice']);
        $this->approveAll();
        $this->assertSame(6000.0, $this->balance($this->cheche));

        $this->send('POST', 'refunds', ['source' => 'deposit', 'destination' => 'paid_out', 'student_id' => $this->amani->id, 'fee_category_id' => $this->caution->id, 'amount' => 2000, 'method' => 'cash', 'reason' => 'Leaving']);
        $this->approveAll();
        $this->assertSame(-1000.0, $this->balance($this->amani), 'Giving a deposit back is not a new debt.');

        // Money in the school's hands: all received, less reversed and refunded.
        $revenue = $this->send('GET', 'revenue?from=2026-01-01&to=2026-03-31');
        $this->assertEquals(25500 + 4000, collect($revenue['collected_by_method'])->sum('amount'));
        $this->assertEquals(0, $revenue['liabilities']['deposits_held']);
        $this->assertEquals(1000, $revenue['liabilities']['prepaid']);
        $this->assertEquals(0, $revenue['liabilities']['unidentified']);
        $this->assertNotContains('Caution money', collect($revenue['billed_by_category'])->pluck('name'));

        // What was billed is paid, settled another way, or still owed by somebody.
        $overview = $this->send('GET', "overview?academic_year_id={$this->year->id}");
        $owedFees = collect($this->send('GET', 'arrears?group_by=category')['rows'])->where('label', '!=', 'Caution money')->sum('outstanding');
        $this->assertEquals($overview['billed'] - $overview['credited'] - $overview['aid'], $overview['collected'] + $overview['settled_otherwise'] + $owedFees + $overview['sponsors_owe']);

        $family = $this->send('GET', "guardians/{$parent}/statement?academic_year_id={$this->year->id}");
        $this->assertEquals(7000, $family['closing']);

        // Everything prints, including the batches one area runs with another's pages.
        $invoice = FeeDocument::query()->firstOrFail()->id;
        foreach (["documents/{$invoice}/pdf", "payments/{$payment['id']}/pdf", "payments/{$cash['id']}/pdf", "guardians/{$parent}/invoice/pdf?term_id={$term}", "students/{$this->amani->id}/statement/pdf?academic_year_id={$this->year->id}", "guardians/{$parent}/statement/pdf?academic_year_id={$this->year->id}"] as $pdf) {
            $this->assertStringStartsWith('%PDF', (string) $this->as($this->admin)->get("/api/finance/{$pdf}")->assertOk()->getContent(), $pdf);
            $this->actingForSchool($this->school);
        }
        foreach (['invoices' => ['term_id' => $term, 'class_id' => $this->class->id], 'statements' => ['academic_year_id' => $this->year->id, 'class_id' => $this->class->id], 'notices' => ['guardian_ids' => [$parent]]] as $kind => $params) {
            $batch = $this->send('POST', 'print-batches', ['kind' => $kind, 'params' => $params]);
            $this->assertSame(['completed', null], array_values(array_intersect_key($this->send('GET', "print-batches/{$batch['id']}"), array_flip(['error', 'status']))), $kind);
        }
    }

    public function test_an_opening_credit_can_be_reversed_and_imported_again(): void
    {
        $body = ['academic_year_id' => $this->year->id, 'as_of' => '2026-01-01', 'dry_run' => false, 'rows' => [
            ['assessment_no' => $this->amani->assessment_no, 'amount' => -700], ['assessment_no' => $this->baraka->assessment_no, 'amount' => 900],
        ]];
        $this->assertTrue($this->send('POST', 'opening-balances/import', $body)['committed']);
        $this->assertSame([-700.0, 900.0], [$this->balance($this->amani), $this->balance($this->baraka)]);
        $this->assertBooksAgree();

        $payment = $this->send('GET', "payments?student_id={$this->amani->id}")[0]['id'];
        $this->send('POST', "payments/{$payment}/reversal", ['reason' => 'Wrong amount']);
        $this->approveAll();
        $this->assertTrue($this->send('POST', 'opening-balances/import', ['rows' => [['assessment_no' => $this->amani->assessment_no, 'amount' => -650]]] + $body)['committed']);
        $this->assertSame(-650.0, $this->balance($this->amani));
        $this->assertBooksAgree();
    }

    public function test_removing_the_module_closes_finance_and_adding_it_back_restores_it(): void
    {
        $this->charge($this->amani, [[$this->tuition, 1000, '2026-01-31']]);
        app(SchoolModules::class)->set($this->school, 'finance', false, null, $this->superadmin, 'Not renewed');

        foreach ([$this->admin, $this->superadmin] as $user) {
            $this->as($user)->getJson('/api/finance/documents')->assertForbidden()->assertJsonPath('module_required', 'finance');
        }
        $this->as($this->admin)->getJson("/api/students/{$this->amani->id}")->assertOk();

        app(SchoolModules::class)->set($this->school, 'finance', true, 5000, $this->superadmin, 'Renewed');
        $this->flushHeaders();
        $this->assertCount(1, $this->send('GET', 'documents'));
        $this->assertSame(1000.0, $this->balance($this->amani));
    }

    public function test_approving_needs_to_see_what_is_approved(): void
    {
        $id = $this->send('POST', 'notes', ['type' => 'debit_note', 'student_id' => $this->amani->id, 'reason' => 'Damage', 'lines' => [['fee_category_id' => $this->tuition->id, 'description' => 'Window', 'amount' => 50, 'due_on' => '2026-03-31']]])['id'];
        $approval = $this->send('GET', 'approvals?status=pending')[0];
        $this->assertSame($id, $approval['subject_id']);

        $blind = $this->staffWith('access_admin_app', 'approve_finance');
        $this->as($blind)->postJson("/api/finance/approvals/{$approval['id']}/approve")->assertForbidden();
        $seeing = $this->staffWith('access_admin_app', 'approve_finance', 'view_finance');
        $this->as($seeing)->postJson("/api/finance/approvals/{$approval['id']}/approve")->assertOk();
        $this->as($seeing)->postJson('/api/finance/payments', [])->assertForbidden();
    }

    /** The fail-closed scope covers every finance model, so no area can have forgotten it. */
    public function test_every_finance_model_is_tenant_scoped(): void
    {
        $models = collect(File::files(app_path('Domain/Finance/Models')))->map(fn ($f) => 'App\\Domain\\Finance\\Models\\'.$f->getFilenameWithoutExtension());
        $this->assertGreaterThan(20, $models->count());

        foreach ($models as $model) {
            $this->assertContains(BelongsToSchool::class, class_uses_recursive($model), $model);
            $this->assertTrue(Schema::hasColumn((new $model)->getTable(), 'school_id'), $model);
        }
    }

    public function test_another_schools_records_cannot_be_reached_by_id(): void
    {
        $line = $this->charge($this->amani, [[$this->tuition, 1000, '2026-01-31']])->lines[0];
        $payment = $this->pay(500, [[$this->amani, 500]]);
        $guardian = $this->guardian();

        /** @var School $other */
        $other = $this->financeSchool('Riverside');
        $theirs = User::factory()->withRole(Role::SCHOOL_ADMIN)->create(['school_id' => $other->id]);

        foreach (["documents/{$line->fee_document_id}", "documents/{$line->fee_document_id}/pdf", "payments/{$payment->id}", "payments/{$payment->id}/pdf", "guardians/{$guardian->id}", "guardians/{$guardian->id}/statement?academic_year_id={$this->year->id}", "students/{$this->amani->id}/account", "students/{$this->amani->id}/statement?academic_year_id={$this->year->id}"] as $path) {
            $status = $this->as($theirs)->getJson("/api/finance/{$path}")->status();
            $this->assertContains($status, [404, 422], "{$path} answered {$status}");
        }
        $this->as($theirs)->postJson('/api/finance/payments', ['payer_type' => 'other', 'payer_name' => 'X', 'method' => 'cash', 'amount' => 10, 'received_on' => '2026-03-01', 'splits' => [['student_id' => $this->amani->id, 'amount' => 10]]])->assertUnprocessable();
        foreach (['documents', 'payments', 'guardians', 'arrears?group_by=student', 'refunds', 'approvals'] as $list) {
            $data = $this->as($theirs)->getJson("/api/finance/{$list}")->assertOk()->json('data');
            $this->assertSame([], $data['rows'] ?? $data, $list);
        }
        $this->assertSame(1, Guardian::query()->count());
    }
}
