<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Examination\Models\Exam;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Printing\StatementPrint;
use App\Domain\Finance\Repositories\StatementRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FinanceFixture;
use Tests\Support\FinanceReportScenario;
use Tests\TestCase;

/** Statements of account for a pupil and a family. */
class FeeStatementsTest extends TestCase
{
    use FinanceFixture;
    use FinanceReportScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    private function statement(string $path): array
    {
        $data = $this->as($this->admin)->getJson("/api/finance/{$path}")->assertOk()->json('data');
        $this->actingForSchool($this->school);

        return $data;
    }

    public function test_closing_is_the_balance_for_every_pupil_and_the_family(): void
    {
        ['students' => $students, 'guardian' => $guardian] = $this->mixedSchool();
        $balance = fn ($s) => app(StudentAccounts::class)->summary($s->id)['balance'] / 100;

        foreach ($students as $student) {
            $statement = $this->statement("students/{$student->id}/statement?academic_year_id={$this->year->id}");
            $this->assertEquals($balance($student), $statement['closing'], $student->first_name);
            $this->assertEquals($statement['closing'], end($statement['entries'])['balance']);
            $this->assertSame($statement['entries'], collect($statement['entries'])->sortBy('date')->values()->all());
        }

        $family = $this->statement("guardians/{$guardian->id}/statement");
        $this->assertEqualsWithDelta($balance($students[0]) + $balance($students[1]), $family['closing'], 0.001);
        $this->assertSame(['Amani Test', 'Baraka Test'], array_column($family['students'], 'full_name'));
        $this->assertStringStartsWith('Amani Test: ', $family['entries'][0]['description']);
    }

    public function test_a_term_opens_where_the_last_one_closed_and_holidays_are_not_lost(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->tuition, 5000, '2026-01-31']], '2026-01-02');   // before the term opened
        $this->pay(3000, [[$student, 3000]], '2026-04-20');                              // in the holidays
        $this->charge($student, [[$this->tuition, 4000, '2026-05-31']], '2026-05-04', term: $this->terms[2]);

        $path = fn (int $n) => "students/{$student->id}/statement?term_id={$this->terms[$n]->id}";
        [$first, $second, $third] = [$this->statement($path(1)), $this->statement($path(2)), $this->statement($path(3))];

        $this->assertEquals([0, 2, 2000], [$first['opening'], count($first['entries']), $first['closing']]);
        $this->assertEquals([2000, 1, 6000], [$second['opening'], count($second['entries']), $second['closing']]);
        $this->assertEquals([6000, 0, 6000], [$third['opening'], count($third['entries']), $third['closing']]);
        $this->assertSame(['2026-01-01', '2026-05-03'], [$first['period']['from'], $first['period']['to']]);
        $this->assertSame(['2026-09-01', '2026-12-31'], [$third['period']['from'], $third['period']['to']]);
        $this->assertSame('Term 1', $first['period']['term_name']);
    }

    public function test_deposits_refunds_and_reversals_read_correctly(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->caution, 5000, '2026-01-31'], [$this->tuition, 2000, '2026-01-31']]);
        $this->pay(5000, [[$student, 5000]], '2026-01-10');
        $payment = $this->pay(1000, [[$student, 1000]], '2026-01-12', PaymentMethod::Cheque);
        $this->reversePayment($payment, '2026-01-20');
        $this->useDeposit($student, $this->caution, 2000, '2026-02-01');
        $this->refund(['source' => 'deposit', 'student_id' => $student->id, 'fee_category_id' => $this->caution->id, 'amount' => 1000, 'refunded_on' => '2026-02-05']);
        $this->refund(['source' => 'deposit', 'student_id' => $student->id, 'fee_category_id' => $this->caution->id, 'amount' => 900, 'refunded_on' => null, 'status' => 'pending']);

        $entries = $this->statement("students/{$student->id}/statement")['entries'];
        $this->assertEquals([
            ['invoice', 7000, 0, 7000], ['payment', 0, 5000, 2000], ['payment', 0, 1000, 1000], ['reversal', 1000, 0, 2000],
            ['deposit_transfer', 0, 2000, 0], ['deposit_release', 0, 1000, -1000], ['refund', 1000, 0, 0],
        ], array_map(fn (array $e) => [$e['type'], $e['debit'], $e['credit'], $e['balance']], $entries));
        $this->assertSame('Payment reversed: Bounced', $entries[3]['description']);
        $this->assertSame(0, app(StudentAccounts::class)->summary($student->id)['balance']);
    }

    public function test_pdfs(): void
    {
        ['students' => [$student], 'guardian' => $guardian] = $this->mixedSchool();
        $this->pupil('Never Billed');

        foreach (["students/{$student->id}/statement/pdf", "guardians/{$guardian->id}/statement/pdf?term_id={$this->terms[1]->id}"] as $path) {
            $response = $this->as($this->admin)->get("/api/finance/{$path}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }

        $this->actingForSchool($this->school);
        $print = app(StatementPrint::class);
        $batch = $print->render(['academic_year_id' => $this->year->id, 'class_id' => $this->class->id]);
        $this->assertSame(3, $batch['count'], 'A pupil never billed gets no page.');
        $this->assertStringStartsWith('%PDF', $batch['pdf']);
        $this->assertSame(0, $print->render(['academic_year_id' => $this->year->id, 'term_id' => null, 'class_id' => $this->makeClass('Empty')->id])['count']);
    }

    public function test_report_entries_offer_the_balance_when_the_school_has_finance(): void
    {
        ['students' => [$amani, $baraka]] = $this->mixedSchool();   // Baraka is paid ahead
        $exam = Exam::factory()->create(['school_id' => $this->school->id, 'academic_year_id' => $this->year->id]);
        $exam->classes()->attach($this->class->id, ['school_id' => $this->school->id]);
        $rows = fn () => collect($this->as($this->admin)->getJson("/api/exams/{$exam->id}/report-entries?class_id={$this->class->id}")->assertOk()->json('data.students'))->keyBy('student_id');

        $students = $rows();
        $this->assertCount(3, $students);
        $this->actingForSchool($this->school);
        $this->assertEquals(app(StudentAccounts::class)->summary($amani->id)['balance'] / 100, $students[$amani->id]['finance_balance']);
        $this->assertEquals(0, $students[$baraka->id]['finance_balance']);
        $this->assertNull($students[$amani->id]['fee_balance'], 'Only offered, never typed in for the teacher.');

        app(SchoolModules::class)->set($this->school, Modules::FINANCE, false, null, null, 'Test');
        $this->assertSame([null], $rows()->pluck('finance_balance')->unique()->values()->all());
    }

    public function test_permissions_and_other_schools(): void
    {
        ['students' => $students, 'guardian' => $guardian] = $this->mixedSchool();
        $paths = ["students/{$students[0]->id}/statement", "students/{$students[0]->id}/statement/pdf", "guardians/{$guardian->id}/statement", "guardians/{$guardian->id}/statement/pdf"];

        $other = $this->financeSchool('Riverside');
        $staff = $this->staffWith('manage_fee_setup');
        foreach ($paths as $path) {
            $this->as($staff)->getJson("/api/finance/{$path}")->assertForbidden();
            $this->as($this->superadmin)->withHeader('X-School', $other->slug)->getJson("/api/finance/{$path}")->assertNotFound();
        }

        $this->assertCount(0, (new StatementRepository($other->id))->entries(array_map(fn ($s) => $s->id, $students), '2026-12-31'));
    }
}
