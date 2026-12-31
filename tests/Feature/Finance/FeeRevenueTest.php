<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Repositories\RevenueRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FinanceFixture;
use Tests\Support\FinanceReportScenario;
use Tests\TestCase;

/** GET /api/finance/revenue and /overview. */
class FeeRevenueTest extends TestCase
{
    use FinanceFixture;
    use FinanceReportScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    private function report(string $path): array
    {
        $data = $this->as($this->admin)->getJson("/api/finance/{$path}")->assertOk()->json('data');
        $this->actingForSchool($this->school);

        return $data;
    }

    public function test_revenue_is_income_only_and_the_rest_is_a_liability(): void
    {
        $this->mixedSchool();
        $data = $this->report('revenue?from=2026-01-01&to=2026-03-31');

        // Tuition 10,000.50 + 1,200 + 8,000 + 9,000. No deposit, nothing brought forward.
        $this->assertEquals([
            ['id' => $this->tuition->id, 'name' => 'Tuition', 'billed' => 28200.5, 'credited' => 0, 'aid' => 1000, 'sponsored' => 4000, 'net' => 27200.5],
            ['id' => $this->transport->id, 'name' => 'Transport', 'billed' => 3250, 'credited' => 700, 'aid' => 0, 'sponsored' => 0, 'net' => 2550],
        ], $data['billed_by_category']);

        // The bounced cheque nets to nothing; the opening credit and the deposit transfer were not received.
        $this->assertEqualsCanonicalizing([
            ['method' => 'cash', 'amount' => 5000], ['method' => 'mpesa', 'amount' => 6777], ['method' => 'bank', 'amount' => 1500],
        ], $data['collected_by_method']);

        // Amani 4,000: 1,500 brought forward, 2,500 tuition. Baraka 1,200. The sponsor 1,500.
        $this->assertEquals([
            ['id' => $this->tuition->id, 'name' => 'Tuition', 'collected' => 5200], ['id' => null, 'name' => 'Brought forward', 'collected' => 1500],
        ], $data['collected_by_category']);

        $this->assertEquals(['prepaid' => 500, 'unidentified' => 777, 'deposits_held' => 2000], $data['liabilities']);
        $this->assertEquals(800, $data['refunds']);
    }

    public function test_a_reversal_lowers_its_own_month_and_not_a_closed_one(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->tuition, 3000, '2026-01-31']]);
        $payment = $this->pay(2000, [[$student, 2000]], '2026-01-20');
        $january = $this->report('revenue?from=2026-01-01&to=2026-01-31');
        $this->assertEquals([2000, 2000], [$january['collected_by_method'][0]['amount'], $january['collected_by_category'][0]['collected']]);

        $this->reversePayment($payment, '2026-02-10');
        $this->assertSame($january, $this->report('revenue?from=2026-01-01&to=2026-01-31'));

        $february = $this->report('revenue?from=2026-02-01&to=2026-02-28');
        $this->assertEquals([['method' => 'cash', 'amount' => -2000]], $february['collected_by_method']);
        $this->assertEquals(-2000, $february['collected_by_category'][0]['collected']);
        $this->assertSame([], $this->report('revenue?from=2026-01-01&to=2026-02-28')['collected_by_method']);
    }

    public function test_overview(): void
    {
        ['students' => $students] = $this->mixedSchool();
        $data = $this->report('overview');

        // Billed 32,950.50 with what was brought forward.
        $this->assertEquals([32950.5, 700, 1000, 6700], [$data['billed'], $data['credited'], $data['aid'], $data['collected']]);
        $this->assertGreaterThan(0, $data['settled_otherwise']);
        $this->assertEquals(round((6700 + $data['settled_otherwise']) * 100 / 31250.5, 1), $data['collection_rate']);
        $this->assertEquals([500, 777, 2000, 2500], [$data['prepaid'], $data['unidentified'], $data['deposits_held'], $data['sponsors_owe']]);

        $summaries = array_map(fn ($s) => app(StudentAccounts::class)->summary($s->id), $students);
        $this->assertEquals(array_sum(array_column($summaries, 'outstanding')) / 100, $data['outstanding']);
        $this->assertEquals(array_sum(array_column($summaries, 'overdue')) / 100, $data['overdue']);
        $this->assertEquals(array_sum(array_column($summaries, 'deposits_held')) / 100, $data['deposits_held']);
        $this->assertEquals($data['outstanding'], array_sum($data['ageing']));

        $this->assertSame(['Tuition', 'Transport', 'Brought forward'], array_column($data['by_category'], 'name'));
        $this->assertEquals($data['billed'], array_sum(array_column($data['by_category'], 'billed')));
        $this->assertSame(0, $data['pending_approvals']);
        $this->assertCount(5, $data['recent_payments']);
        $this->assertEquals([777, 777, []], [$data['recent_payments'][0]['amount'], $data['recent_payments'][0]['unidentified'], $data['recent_payments'][0]['students']]);

        $term = $this->report("overview?academic_year_id={$this->year->id}&term_id={$this->terms[2]->id}");
        $this->assertEquals([9000, 0, 8600, 0], [$term['billed'], $term['collected'], $term['outstanding'], $term['sponsors_owe']]);
        $this->assertNull($this->report("overview?term_id={$this->terms[3]->id}")['collection_rate']);
    }

    public function test_what_was_refunded_from_unidentified_money_is_no_longer_held(): void
    {
        $payment = $this->pay(900, on: '2026-02-01', method: PaymentMethod::Bank);
        $refund = $this->refund(['source' => 'unidentified', 'fee_payment_id' => $payment->id, 'amount' => 900, 'refunded_on' => '2026-02-10']);
        $split = $payment->splits()->create(['school_id' => $this->school->id, 'amount' => 900, 'split_on' => '2026-02-10']);
        $split->allocations()->create(['school_id' => $this->school->id, 'fee_refund_id' => $refund->id, 'amount' => 900, 'allocated_on' => '2026-02-10']);

        $repository = new RevenueRepository($this->school->id);
        $this->assertSame(['prepaid' => 0, 'unidentified' => 90000, 'deposits_held' => 0], $repository->liabilities('2026-02-09'));
        $this->assertSame(['prepaid' => 0, 'unidentified' => 0, 'deposits_held' => 0], $repository->liabilities('2026-02-10'));
    }

    public function test_permissions_dates_and_other_schools(): void
    {
        $this->mixedSchool();
        foreach (['overview', 'revenue'] as $path) {
            $this->as($this->staffWith('issue_fee_invoices'))->getJson("/api/finance/{$path}")->assertForbidden();
        }
        $this->as($this->admin)->getJson('/api/finance/revenue?from=2026-03-01&to=2026-02-01')->assertUnprocessable();
        $this->assertSame('2026-01-01', $this->report('revenue')['from']);

        $repository = new RevenueRepository($this->financeSchool('Riverside')->id);
        $period = ['2026-01-01', '2026-12-31'];
        $this->assertSame(['billed' => [], 'credited' => [], 'aid' => [], 'sponsored' => []], $repository->billedInPeriod(...$period));
        $this->assertSame([], array_filter($repository->standingFor('2026-12-31', null, null)));
        $this->assertSame([[], [], 0, 0], [$repository->collectedByMethod(...$period), $repository->collectedByCategory(...$period), $repository->refunded(...$period), $repository->sponsorsOwe('2026-12-31')]);
        $this->assertSame([0, 0, 0], array_values($repository->liabilities('2026-12-31')));
        $this->assertCount(0, $repository->incomeCategories());
    }

    public function test_an_opening_balance_is_not_billed_again(): void
    {
        $this->charge($this->pupil(), [[null, 5000, '2025-12-31']], '2026-01-01', DocumentType::OpeningBalance);

        $this->assertSame([], $this->report('revenue')['billed_by_category']);
    }
}
