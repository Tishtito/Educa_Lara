<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FeePayment;
use App\Domain\People\Models\Role;
use App\Domain\People\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FeePaymentFixture;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** Payments from a statement: all of the rows or none. */
class FeePaymentImportTest extends TestCase
{
    use FeePaymentFixture;
    use FinanceFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function import(array $rows, bool $dryRun = false): array
    {
        $data = $this->as($this->admin)->postJson('/api/finance/payments/import', ['dry_run' => $dryRun, 'method' => 'mpesa', 'rows' => $rows])->assertOk()->json('data');
        $this->actingForSchool($this->school);

        return $data;
    }

    public function test_rows_are_previewed_then_recorded_and_settled(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->tuition, 1000, '2026-01-31']]);
        $rows = [
            ['received_on' => '2026-03-01', 'amount' => 600, 'reference' => 'AAA1', 'payer_name' => 'Mary', 'assessment_no' => ' '.strtolower($student->assessment_no)],
            ['received_on' => '02/03/2026', 'amount' => '1,500.50', 'reference' => 'AAA2', 'assessment_no' => $student->assessment_no],
            ['received_on' => '2026-03-03', 'amount' => '70', 'reference' => 'AAA3', 'assessment_no' => 'NOBODY'],
            ['received_on' => '2026-03-03', 'amount' => '80', 'reference' => 'AAA4'],
        ];

        $dry = $this->import($rows, true);
        $this->assertSame([4, 4, [], 0, false], [$dry['total'], $dry['valid'], $dry['errors'], $dry['created'], $dry['committed']]);
        $this->assertSame([false, false, true, true], array_column($dry['preview'], 'unidentified'));
        $this->assertSame([[3, 'NOBODY', 70], [4, null, 80]], array_map(fn ($r) => [$r['row'], $r['assessment_no'], $r['amount']], $dry['unidentified']));
        $this->assertSame([$student->id, 1500.5, '2026-03-02'], [$dry['preview'][1]['student']['id'], $dry['preview'][1]['amount'], $dry['preview'][1]['received_on']]);
        $this->assertSame(0, FeePayment::query()->count());

        $done = $this->import($rows);
        $this->assertSame([4, true], [$done['created'], $done['committed']]);
        $this->assertSame([0.0, 1100.5], [$this->account($student)['outstanding'], $this->account($student)['prepaid']]);
        $this->assertSame(['transfer:AAA1', 'transfer:AAA2', 'transfer:AAA3', 'transfer:AAA4'], FeePayment::query()->orderBy('id')->pluck('reference_key')->all());

        // The same file again records nothing.
        $again = $this->import($rows);
        $this->assertSame([0, 0, false], [$again['valid'], $again['created'], $again['committed']]);
        $this->assertStringContainsString('RCT-2026-00001', $again['errors'][0]['message']);
        $this->assertSame(4, FeePayment::query()->count());
    }

    public function test_one_bad_row_stops_them_all(): void
    {
        $this->pay(5)->forceFill(['reference_key' => 'transfer:USED1'])->save();
        $good = ['received_on' => '2026-03-01', 'amount' => 10, 'reference' => 'OK1'];

        $result = $this->import([
            $good,
            ['reference' => 'ok 1'] + $good,
            ['reference' => 'used1'] + $good,
            ['reference' => '', 'amount' => '-4', 'received_on' => '31/02/2026'] + $good,
            ['reference' => 'OK2', 'received_on' => '2026-03-16'] + $good,
            ['reference' => 'OK3', 'payer_name' => str_repeat('x', 161)] + $good,
            ['reference' => ['nested'], 'amount' => ['nested']] + $good,
        ]);

        $this->assertSame([[2, 'reference'], [3, 'reference'], [4, 'received_on'], [4, 'amount'], [4, 'reference'], [5, 'received_on'], [6, 'payer_name'], [7, 'amount'], [7, 'reference']],
            array_map(fn ($e) => [$e['row'], $e['field']], $result['errors']));
        $this->assertSame([7, 1, false], [$result['total'], $result['valid'], $result['committed']]);
        $this->assertSame(1, FeePayment::query()->count());
    }

    public function test_limits(): void
    {
        $row = ['received_on' => '2026-03-01', 'amount' => 10, 'reference' => 'X'];
        $this->as($this->admin)->postJson('/api/finance/payments/import', ['dry_run' => true, 'method' => 'mpesa', 'rows' => array_fill(0, 2001, $row)])->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->as($this->admin)->postJson('/api/finance/payments/import', ['dry_run' => true, 'method' => 'deposit_transfer', 'rows' => [$row]])->assertUnprocessable()->assertJsonValidationErrors('method');
    }

    public function test_an_assessment_number_of_another_school_stays_unidentified(): void
    {
        $student = $this->pupil();
        $home = $this->school;
        $this->school = $this->financeSchool('Riverside');
        $stranger = User::factory()->withRole(Role::SCHOOL_ADMIN)->create(['school_id' => $this->school->id]);

        $this->as($stranger)->postJson('/api/finance/payments/import', ['dry_run' => false, 'method' => 'bank', 'rows' => [['received_on' => '2026-03-01', 'amount' => 10, 'reference' => 'X', 'assessment_no' => $student->assessment_no]]])
            ->assertOk()->assertJsonPath('data.created', 1)->assertJsonPath('data.unidentified.0.row', 1);
        $this->assertMoneyAddsUp();
        $this->school = $home;
        $this->actingForSchool($home);
        $this->assertSame(0, FeePayment::query()->count());
    }
}
