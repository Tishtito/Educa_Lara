<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\People\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingFixture;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** Balances from before the school used the module. */
class OpeningBalancesTest extends TestCase
{
    use BillingFixture;
    use FinanceFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    private function import(array $rows, bool $dryRun = false, array $extra = []): TestResponse
    {
        return $this->as($this->admin)->postJson('/api/finance/opening-balances/import', $extra + [
            'academic_year_id' => $this->year->id, 'as_of' => '2026-01-01', 'dry_run' => $dryRun, 'rows' => $rows,
        ]);
    }

    private function row(Student $student, mixed $amount): array
    {
        return ['assessment_no' => $student->assessment_no, 'amount' => $amount];
    }

    public function test_debts_and_credits_are_brought_forward_and_settled(): void
    {
        [$owes, $ahead, $even] = [$this->pupil('Amani', guardian: $this->guardian()), $this->pupil('Baraka'), $this->pupil('Chege')];
        $this->charge($ahead, [[$this->tuition, 1000, '2026-01-31']]);
        $rows = [$this->row($owes, '12,500.50'), $this->row($ahead, -300), $this->row($even, 0)];

        $this->import($rows, dryRun: true)->assertOk()->assertJsonPath('data.valid', 3)->assertJsonPath('data.committed', false)->assertJsonPath('data.preview.0.amount', 12500.5);
        $this->assertSame(0, FeePayment::query()->count());

        $this->import($rows)->assertOk()->assertJsonPath('data.created', 2)->assertJsonPath('data.committed', true)->assertJsonPath('data.errors', []);

        $document = FeeDocument::query()->where('type', 'opening_balance')->with('lines')->sole();
        $this->assertSame(['OB-2026-00001', '12500.50', 'Test Parent', null, '2026-01-01'],
            [$document->number, $document->total, $document->guardian_name, $document->lines[0]->fee_category_id, $document->lines[0]->due_on->toDateString()]);
        $this->assertEquals([12500.5, 12500.5], [$this->account($owes)['outstanding'], $this->account($owes)['overdue']]);

        $payment = FeePayment::query()->with('splits')->sole();
        $this->assertSame(['opening', false, $ahead->id], [$payment->method->value, $payment->method->isReceipt(), $payment->splits[0]->student_id]);
        $this->assertEquals([700, 0], [$this->account($ahead)['outstanding'], $this->account($ahead)['prepaid']]);

        $this->assertStringStartsWith('%PDF', $this->get("/api/finance/documents/{$document->id}/pdf")->assertOk()->getContent());

        // Each only once a year, whichever way it went.
        $this->import([$this->row($owes, 5), $this->row($ahead, 5), $this->row($even, 5)])->assertOk()->assertJsonPath('data.committed', false)
            ->assertJsonPath('data.errors.0.row', 1)->assertJsonPath('data.errors.1.row', 2)->assertJsonCount(2, 'data.errors');
        $this->assertEquals(0, $this->account($even)['billed']);
    }

    public function test_one_bad_row_stops_the_whole_file(): void
    {
        [$a, $b] = [$this->pupil('Amani'), $this->pupil('Baraka')];

        $response = $this->import([$this->row($a, 100), $this->row($a, 100), $this->row($b, 'lots'), $this->row($b, 1.005), ['assessment_no' => 'NOBODY', 'amount' => 1], ['amount' => 1]])
            ->assertOk()->assertJsonPath('data.committed', false)->assertJsonPath('data.valid', 1);

        $this->assertSame([[2, 'assessment_no'], [3, 'amount'], [4, 'assessment_no'], [4, 'amount'], [5, 'assessment_no'], [6, 'assessment_no']],
            array_map(fn ($e) => [$e['row'], $e['field']], $response->json('data.errors')));
        $this->assertSame(0, FeeDocument::query()->count());
    }

    public function test_limits_and_other_schools(): void
    {
        $student = $this->pupil();
        $this->import(array_fill(0, 2001, $this->row($student, 1)))->assertStatus(422);
        $this->import([$this->row($student, 1)], extra: ['as_of' => '2026-03-16'])->assertStatus(422);

        $other = $this->financeSchool('Riverside');
        $theirs = $this->tenancy()->asSchool($other, fn () => Student::factory()->create(['school_id' => $other->id]));
        $this->import([$this->row($theirs, 1)])->assertOk()->assertJsonPath('data.committed', false)->assertJsonPath('data.errors.0.field', 'assessment_no');
    }
}
