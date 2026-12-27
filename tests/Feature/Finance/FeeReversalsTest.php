<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Payments\ReceiptPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\FeePaymentFixture;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** Reversing a payment: asked for, then approved, and everything it paid is owed again. */
class FeeReversalsTest extends TestCase
{
    use FeePaymentFixture;
    use FinanceFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    private function ask(int $paymentId): TestResponse
    {
        return $this->as($this->admin)->postJson("/api/finance/payments/{$paymentId}/reversal", ['reason' => 'Bounced cheque']);
    }

    private function refuseApproval(int $paymentId): void
    {
        try {
            $this->approve(ApprovalSubject::Reversal, $paymentId);
            $this->fail('The reversal was approved.');
        } catch (FinanceRuleViolation) {
            $this->assertSame('recorded', FeePayment::query()->findOrFail($paymentId)->status->value);
        }
    }

    public function test_nothing_changes_until_it_is_approved_then_all_of_it_does(): void
    {
        [$a, $b] = [$this->pupil(), $this->pupil('Baraka')];
        $this->charge($a, [[$this->tuition, 1000, '2026-01-31']]);
        $this->charge($b, [[$this->tuition, 1000, '2026-01-31']]);
        $id = $this->record(['amount' => 2000, 'method' => 'cheque', 'reference' => 'CHQ 1', 'splits' => [['student_id' => $a->id, 'amount' => 800], ['student_id' => $b->id, 'amount' => 1100]]])->json('data.id');

        $this->ask($id)->assertCreated()->assertJsonPath('data.reversal_pending', true)->assertJsonPath('data.status', 'recorded');
        $this->ask($id)->assertConflict();
        $this->assertSame([200.0, 100.0], [$this->account($a)['outstanding'], $this->account($b)['prepaid']]);

        $this->approve(ApprovalSubject::Reversal, $id);
        $this->assertSame([1000.0, 1000.0, 0.0], [$this->account($a)['outstanding'], $this->account($b)['outstanding'], $this->account($b)['prepaid']]);

        $data = $this->as($this->admin)->getJson("/api/finance/payments/{$id}")->assertOk()->json('data');
        $this->assertSame(['reversed', '2026-03-15', 'Bounced cheque', 0, ['Amani Test', 'Baraka Test'], false, []],
            [$data['status'], $data['reversed_on'], $data['reversal_reason'], $data['unidentified'], $data['students'], $data['reversal_pending'], $data['splits'][0]['allocations']]);
        $this->as($this->admin)->getJson('/api/finance/payments')->assertJsonPath('meta.totals', ['received' => 0, 'unidentified' => 0]);

        $this->actingForSchool($this->school);
        $payment = FeePayment::query()->findOrFail($id);
        $this->assertSame([null, $this->admin->id], [$payment->reference_key, $payment->reversed_by]);
        $html = view('finance.receipt', ['page' => app(ReceiptPage::class)->build($payment), 'school' => $this->school])->render();
        $this->assertStringContainsString('REVERSED', $html);
        $this->assertStringContainsString('Bounced cheque', $html);
        $this->as($this->admin)->get("/api/finance/payments/{$id}/pdf")->assertOk();

        // The same slip can be recorded again, and a reversed payment is closed for good.
        $this->record(['amount' => 200, 'method' => 'cheque', 'reference' => 'chq1'])->assertCreated();
        $this->ask($id)->assertConflict();
        $this->as($this->admin)->postJson("/api/finance/payments/{$id}/splits", ['splits' => [['student_id' => $a->id, 'amount' => 1]]])->assertConflict();
        $this->as($this->admin)->putJson("/api/finance/splits/{$data['splits'][0]['id']}/allocations", ['allocations' => []])->assertConflict();
    }

    public function test_a_rejected_reversal_leaves_the_payment_and_can_be_asked_again(): void
    {
        $payment = $this->pay(100, [[$this->pupil(), 100]]);
        $this->ask($payment->id)->assertCreated();
        $this->reject(ApprovalSubject::Reversal, $payment->id);

        $this->assertSame('recorded', $payment->refresh()->status->value);
        $this->ask($payment->id)->assertCreated();
    }

    public function test_other_money_of_the_pupil_takes_over_the_charges(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->tuition, 1000, '2026-01-31']]);
        $first = $this->pay(1000, [[$student, 1000]]);
        $this->pay(700, [[$student, 700]], '2026-03-02');

        $this->ask($first->id)->assertCreated();
        $this->approve(ApprovalSubject::Reversal, $first->id);
        $this->assertSame([300.0, 0.0], [$this->account($student)['outstanding'], $this->account($student)['prepaid']]);
    }

    public function test_unidentified_sponsor_mixed_and_opening_payments_reverse(): void
    {
        $sponsor = $this->sponsor();
        $student = $this->pupil();
        $line = $this->charge($student, [[$this->tuition, 5000, '2026-01-31']])->lines[0];
        $application = $this->sponsored($sponsor, $line, 3000);

        $ids = [
            $this->record(['amount' => 900])->json('data.id'),
            $this->record(['payer_type' => 'sponsor', 'fee_sponsor_id' => $sponsor->id, 'amount' => 4000, 'splits' => [['student_id' => $student->id, 'amount' => 500]]])->json('data.id'),
        ];
        $this->actingForSchool($this->school);
        $ids[] = $this->pay(250, [[$student, 250]], method: PaymentMethod::Opening)->id;
        $this->assertSame(1250.0, $this->account($student)['outstanding']);

        foreach ($ids as $id) {
            $this->ask($id)->assertCreated();
            $this->approve(ApprovalSubject::Reversal, $id);
            $this->assertMoneyAddsUp();
        }
        $this->assertSame([2000.0, 3000.0], [$this->account($student)['outstanding'], $this->account($student)['sponsored']]);

        // The award is owed in full again.
        $this->record(['payer_type' => 'sponsor', 'fee_sponsor_id' => $sponsor->id, 'amount' => 3000])
            ->assertJsonPath('data.splits.0.allocations.0.application_id', $application->id)->assertJsonPath('data.splits.0.allocations.0.amount', 3000);
    }

    public function test_money_that_was_refunded_cannot_be_reversed(): void
    {
        $student = $this->pupil();
        $prepaid = $this->pay(1000, [[$student, 1000]]);
        $unknown = $this->pay(1000);
        $this->ask($prepaid->id)->assertCreated();   // asked before the refund, approved after it

        foreach ([['source' => 'prepayment', 'student_id' => $student->id], ['source' => 'unidentified', 'fee_payment_id' => $unknown->id]] as $refund) {
            $id = $this->as($this->admin)->postJson('/api/finance/refunds', $refund + ['destination' => 'paid_out', 'amount' => 10, 'reason' => 'Left'])->assertCreated()->json('data.id');
            $this->approve(ApprovalSubject::Refund, $id);
        }

        $this->ask($unknown->id)->assertConflict();
        $this->refuseApproval($prepaid->id);
    }

    public function test_money_that_paid_a_deposit_since_given_back_or_used_cannot_be_reversed(): void
    {
        foreach (['paid_out', 'fees'] as $destination) {
            $student = $this->pupil(ucfirst(strtr($destination, '_', ' ')));
            $this->charge($student, [[$this->caution, 500, '2026-01-10']]);
            $deposit = $this->pay(500, [[$student, 500]]);
            $fee = $this->charge($student, [[$this->tuition, 500, '2026-02-10']])->lines[0];

            $id = $this->as($this->admin)->postJson('/api/finance/refunds', ['source' => 'deposit', 'destination' => $destination, 'student_id' => $student->id, 'fee_category_id' => $this->caution->id, 'amount' => 500, 'reason' => 'Left'])
                ->assertCreated()->json('data.id');
            $this->approve(ApprovalSubject::Refund, $id);
            $this->ask($deposit->id)->assertCreated();
            $this->refuseApproval($deposit->id);

            // Money freed later from the fees must not pass for the deposit coming back.
            if ($destination === 'fees') {
                $this->credit($fee, 500);
                app(LedgerAllocator::class)->settle($student->id);
                $this->assertSame(500.0, $this->account($student)['prepaid']);
                $this->refuseApproval($deposit->id);

                $transfer = FeePayment::query()->where('method', 'deposit_transfer')->sole();
                $this->ask($transfer->id)->assertConflict();
            }

            $this->actingForSchool($this->school);

            // Nor can the money be moved off the deposit by allocating it again.
            if ($destination === 'paid_out') {
                $this->as($this->admin)->putJson("/api/finance/splits/{$deposit->splits[0]->id}/allocations", ['allocations' => [['line_id' => $fee->id, 'amount' => 500]]])->assertConflict();
                $this->actingForSchool($this->school);
            }
        }
    }
}
