<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Academics\Models\SchoolClass;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\LineBalance;
use App\Domain\Finance\Ledger\LineBalances;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\Finance\Repositories\ArrearsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FinanceFixture;
use Tests\Support\FinanceReportScenario;
use Tests\TestCase;

/** Who owes what, and for how long: GET /api/finance/arrears. */
class FeeArrearsTest extends TestCase
{
    use FinanceFixture;
    use FinanceReportScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    private function arrears(string $query = ''): array
    {
        $data = $this->as($this->admin)->getJson("/api/finance/arrears?{$query}")->assertOk()->json('data');
        $this->actingForSchool($this->school);

        return $data;
    }

    public function test_ages_change_on_the_right_day(): void
    {
        $student = $this->pupil();
        // Days overdue on 2026-03-15 => shillings, each in its own size.
        foreach ([0 => 1, 1 => 2, 30 => 4, 31 => 8, 60 => 16, 61 => 32, 90 => 64, 91 => 128, 180 => 256, 181 => 512] as $days => $amount) {
            $this->charge($student, [[$this->tuition, $amount, now()->subDays($days)->toDateString()]], '2026-01-01');
        }

        $totals = $this->arrears()['totals'];
        $this->assertEquals([
            'students' => 1, 'not_due' => 1, 'd0_30' => 6, 'd31_60' => 24, 'd61_90' => 96, 'd91_180' => 384, 'd180_plus' => 512, 'overdue' => 1022, 'outstanding' => 1023,
        ], $totals);

        $ages = $this->arrears('group_by=age')['rows'];
        $this->assertSame(ArrearsRepository::BUCKETS, array_column($ages, 'key'));
        $this->assertEquals([1, 6, 24, 96, 384, 512], array_column($ages, 'outstanding'));
    }

    public function test_every_grouping_adds_up_to_the_same_and_to_the_ledger(): void
    {
        ['students' => $students, 'guardian' => $guardian] = $this->mixedSchool();
        $ids = array_map(fn ($s) => $s->id, $students);

        $balances = app(LineBalances::class)->forStudents($ids);
        $outstanding = $balances->sum(fn (LineBalance $b) => $b->outstanding()) / 100;
        $overdue = $balances->filter(fn (LineBalance $b) => $b->line->due_on->toDateString() < '2026-03-15')->sum(fn (LineBalance $b) => $b->outstanding()) / 100;
        $this->assertGreaterThan(0, $overdue);

        $expected = null;
        foreach (ArrearsRepository::GROUPS as $group) {
            foreach (['', '&as_of=2026-02-11', '&as_of=2026-06-30'] as $asOf) {
                $data = $this->arrears("group_by={$group}{$asOf}");
                $expected[$asOf] ??= $data['totals'];
                $this->assertSame($expected[$asOf], $data['totals'], $group.$asOf);
                foreach ([...ArrearsRepository::BUCKETS, 'overdue', 'outstanding'] as $column) {
                    $this->assertEqualsWithDelta($data['totals'][$column], array_sum(array_column($data['rows'], $column)), 0.001, "{$group}{$asOf} {$column}");
                }
            }
        }
        $this->assertEquals([$outstanding, $overdue], [$expected['']['outstanding'], $expected['']['overdue']]);

        // Each pupil's row is their own account.
        foreach ($this->arrears('group_by=student')['rows'] as $row) {
            $summary = app(StudentAccounts::class)->summary($row['key']);
            $this->assertEquals([$summary['outstanding'] / 100, $summary['overdue'] / 100, $summary['prepaid'] / 100], [$row['outstanding'], $row['overdue'], $row['prepaid']], $row['label']);
        }
        $accounts = (new ArrearsRepository($this->school->id))->accounts('2026-03-15', $ids);
        foreach ($ids as $id) {
            $this->assertSame(app(StudentAccounts::class)->summary($id)['balance'], ($accounts[$id]['outstanding'] ?? 0) - ($accounts[$id]['prepaid'] ?? 0));
        }

        $labels = fn (string $group) => array_column($this->arrears("group_by={$group}")['rows'], 'label');
        $this->assertContains('No guardian recorded', $labels('guardian'));
        $this->assertContains('Brought forward', array_column($this->arrears('group_by=category&as_of=2026-01-15')['rows'], 'label'));
        $this->assertEqualsCanonicalizing(['Grade A Blue', 'Grade A Green'], $labels('class'));
        $this->assertSame(['Term 1', 'Term 2'], $labels('term'));

        $family = collect($this->arrears('group_by=guardian')['rows'])->firstWhere('key', $guardian->id);
        $this->assertEquals(['0712000009', 500], [$family['phone'], $family['prepaid']]);   // Baraka's 800 ahead, less 300 given back
    }

    public function test_a_past_date_is_not_changed_by_what_happens_later(): void
    {
        $student = $this->pupil();
        [$tuition, $transport] = $this->charge($student, [[$this->tuition, 1000, '2026-01-31'], [$this->transport, 600, '2026-02-10']])->lines->all();
        $payment = $this->pay(700, [[$student, 700]], '2026-02-05');
        $award = $this->award($transport, 100, on: '2026-02-05');
        $before = $this->arrears('as_of=2026-02-20');
        $this->assertEquals([800, 800], [$before['totals']['outstanding'], $before['totals']['overdue']]);

        $this->reversePayment($payment, '2026-03-01');
        $this->credit($tuition, 50, '2026-03-02');
        $award->forceFill(['reversed_on' => '2026-03-03'])->save();
        $this->pay(5000, [[$student, 5000]], '2026-03-04');
        $this->charge($student, [[$this->tuition, 90, '2026-02-01']], '2026-03-05', term: $this->terms[1]);
        app(LedgerAllocator::class)->settle($student->id);

        $this->assertSame($before, $this->arrears('as_of=2026-02-20'));
        $this->assertEquals(1500, $this->arrears('as_of=2026-03-01')['totals']['outstanding'], 'Undone on its own day.');
        $this->assertEquals(0, $this->arrears()['totals']['outstanding']);
        $this->assertSame([], $this->arrears()['rows'], 'Paid-up pupils are not listed.');
    }

    public function test_filters(): void
    {
        ['students' => [$amani, , , $dalia]] = $this->mixedSchool();

        $this->assertSame([$dalia->id], array_column($this->arrears("term_id={$this->terms[2]->id}")['rows'], 'key'));
        $green = SchoolClass::query()->where('name', 'Grade A Green')->value('id');
        $this->assertSame([$dalia->id], array_column($this->arrears("class_id={$green}")['rows'], 'key'));
        $this->assertSame([$amani->id], array_column($this->arrears("fee_category_id={$this->transport->id}")['rows'], 'key'));
        $this->assertEquals($this->arrears()['totals'], $this->arrears("academic_year_id={$this->year->id}")['totals']);

        $this->as($this->admin)->getJson('/api/finance/arrears?group_by=nonsense')->assertUnprocessable();
        $this->as($this->admin)->getJson('/api/finance/arrears?as_of=yesterday')->assertUnprocessable();
    }

    public function test_a_second_primary_guardian_does_not_double_a_debt(): void
    {
        $student = $this->pupil(guardian: $this->guardian());
        GuardianLink::query()->create(['school_id' => $this->school->id, 'guardian_id' => $this->guardian('Other Parent')->id, 'student_id' => $student->id]);
        $this->charge($student, [[$this->tuition, 1000, '2026-01-31']]);

        $this->assertEquals([1000], array_column($this->arrears('group_by=guardian')['rows'], 'outstanding'));
    }

    public function test_only_people_who_may_see_finance_and_only_their_own_school(): void
    {
        $this->mixedSchool();
        $this->as($this->staffWith('record_fee_payments'))->getJson('/api/finance/arrears')->assertForbidden();
        $this->as($this->staffWith('view_finance'))->getJson('/api/finance/arrears')->assertOk();

        $other = $this->financeSchool('Riverside');
        $repository = new ArrearsRepository($other->id);
        $this->assertEquals(0, $repository->totals('2026-03-15')->outstanding);
        foreach (ArrearsRepository::GROUPS as $group) {
            $this->assertCount(0, $repository->grouped($group, '2026-03-15'));
        }
        $this->assertSame([[], [], 0], [$repository->accounts('2026-03-15'), $repository->prepaid('2026-03-15'), $repository->pupils()->count()]);

        // Another school's filter ids are refused, not quietly empty.
        $this->school = $other;
        $foreign = $this->tenancy()->asSchool($other, fn () => $this->category('Theirs'));
        $this->as($this->admin)->getJson("/api/finance/arrears?fee_category_id={$foreign->id}")->assertUnprocessable();
    }
}
