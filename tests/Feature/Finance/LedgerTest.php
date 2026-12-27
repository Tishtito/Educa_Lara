<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\LineBalances;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\NumberSequence;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\People\Models\Student;
use App\Domain\People\Services\StudentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** The shared ledger: what is owed, and how money is put against it. */
class LedgerTest extends TestCase
{
    use FinanceFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    /** @return array<string, int> shillings */
    private function summary(Student $student): array
    {
        return array_map(fn (int $c) => intdiv($c, 100), app(StudentAccounts::class)->summary($student->id));
    }

    public function test_money_is_exact(): void
    {
        $this->assertSame(1250050, Money::cents('12500.50'));
        $this->assertSame(1250050, Money::cents(12500.5));
        $this->assertSame(30, Money::cents(0.1 + 0.2));
        $this->assertSame(-5, Money::cents('-0.05'));
        $this->assertSame('-0.05', Money::decimal(-5));
        $this->assertSame('12500.50', Money::decimal(1250050));
        $this->assertSame(333, Money::percent(1000, '33.33'));
        $this->assertSame(1, Money::percent(1, '50'));
        $this->assertSame('KES 12,500', Money::format(1250000));
    }

    public function test_money_goes_to_the_oldest_due_date_then_fee_type_order_and_the_rest_is_a_prepayment(): void
    {
        $student = $this->pupil();
        $invoice = $this->charge($student, [[$this->transport, 2000, '2026-01-31'], [$this->tuition, 5000, '2026-02-28'], [$this->tuition, 1000, '2026-01-31']]);
        [$transport, $late, $early] = $invoice->lines->all();

        $this->pay(2500, [[$student, 2500]]);
        $balances = app(LineBalances::class)->forStudents([$student->id]);
        $this->assertSame([0, 50000, 500000], [$balances[$early->id]->outstanding(), $balances[$transport->id]->outstanding(), $balances[$late->id]->outstanding()]);

        $this->pay(6000, [[$student, 6000]]);
        $summary = $this->summary($student);
        $this->assertSame([8000, 0, 500, -500], [$summary['paid'], $summary['outstanding'], $summary['prepaid'], $summary['balance']]);

        // The prepayment pays the next charge by itself.
        $this->charge($student, [[$this->tuition, 800, '2026-05-10']], '2026-03-10', term: $this->terms[2]);
        app(LedgerAllocator::class)->settle($student->id);
        $this->assertSame([300, 0], [$this->summary($student)['outstanding'], $this->summary($student)['prepaid']]);
    }

    public function test_a_credit_on_a_paid_charge_frees_the_money_for_other_charges(): void
    {
        $student = $this->pupil();
        [$tuition, $transport] = $this->charge($student, [[$this->tuition, 1000, '2026-01-31'], [$this->transport, 500, '2026-02-28']])->lines->all();
        $this->pay(1000, [[$student, 1000]]);
        $this->credit($tuition, 600);

        app(LedgerAllocator::class)->settle($student->id);

        $balances = app(LineBalances::class)->forStudents([$student->id]);
        $this->assertSame([40000, 0], [$balances[$tuition->id]->paid, $balances[$tuition->id]->outstanding()]);
        $this->assertSame(0, $balances[$transport->id]->outstanding());
        $this->assertSame(100, $this->summary($student)['prepaid']);

        // On no day is the one payment of 1,000 used for more than 1,000.
        foreach (['2026-03-01', '2026-03-14', '2026-03-15', '2026-04-01'] as $day) {
            $used = FeeAllocation::query()->where('allocated_on', '<=', $day)->where(fn ($q) => $q->whereNull('reversed_on')->orWhere('reversed_on', '>', $day))->sum('amount');
            $this->assertLessThanOrEqual(1000, (float) $used, $day);
        }

        $before = FeeAllocation::query()->count();
        app(LedgerAllocator::class)->settle($student->id);
        $this->assertSame($before, FeeAllocation::query()->count(), 'Settling twice changes nothing.');
    }

    public function test_hand_allocation_is_limited_to_what_is_free_and_owed_and_to_one_pupil(): void
    {
        $student = $this->pupil();
        $sibling = $this->pupil('Baraka');
        $line = $this->charge($student, [[$this->tuition, 1000, '2026-01-31']])->lines[0];
        $other = $this->charge($sibling, [[$this->tuition, 1000, '2026-01-31']])->lines[0];
        $split = $this->pay(1500, [[$student, 1500]], settle: false)->splits[0];
        $allocator = app(LedgerAllocator::class);

        foreach ([[$line, 150001], [$line, 100001], [$line, 0], [$other, 100]] as [$to, $cents]) {
            try {
                $allocator->allocate($split, $to, $cents);
                $this->fail("Allocated {$cents}");
            } catch (FinanceRuleViolation) {
                $this->assertSame(0, FeeAllocation::query()->count());
            }
        }

        $allocator->allocate($split, $line, 40000);
        $this->assertSame([600, 1100], [$this->summary($student)['outstanding'], $this->summary($student)['prepaid']]);

        $allocator->release($split);
        $this->assertSame([1000, 1500], [$this->summary($student)['outstanding'], $this->summary($student)['prepaid']]);
    }

    public function test_deposits_are_held_not_spent(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->caution, 5000, '2026-01-31']]);
        $this->pay(3000, [[$student, 3000]]);

        $this->assertSame([$this->caution->id => 300000], app(StudentAccounts::class)->depositsHeld($student->id));
    }

    public function test_a_deposit_used_for_fees_never_pays_another_deposit(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->caution, 500, '2026-01-31'], [$this->tuition, 300, '2026-02-28']]);
        $this->pay(800, [[$student, 800]], method: PaymentMethod::DepositTransfer);

        $this->assertSame([], array_filter(app(StudentAccounts::class)->depositsHeld($student->id)));
        $this->assertSame([500, 500], [$this->summary($student)['outstanding'], $this->summary($student)['prepaid']]);
    }

    public function test_numbers_have_no_gaps_and_need_a_transaction(): void
    {
        $student = $this->pupil();
        $first = $this->charge($student, [[$this->tuition, 1, '2026-01-31']]);

        try {
            DB::transaction(function (): void {
                app(NumberSequence::class)->next('INV', '2026-01-05');
                throw new FinanceRuleViolation('rolled back');
            });
        } catch (FinanceRuleViolation) {
        }

        $second = $this->charge($student, [[$this->tuition, 1, '2026-01-31']]);
        $this->assertSame(['INV-2026-00001', 'INV-2026-00002'], [$first->number, $second->number]);
    }

    public function test_a_pupil_with_fees_cannot_be_deleted_and_other_schools_see_nothing(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->tuition, 100, '2026-01-31']]);

        $other = $this->financeSchool('Riverside');
        $this->tenancy()->asSchool($other, fn () => $this->assertSame(0, FeeDocument::query()->count()));

        $this->expectExceptionMessage('fees are recorded for them');
        app(StudentService::class)->delete($student);
    }
}
