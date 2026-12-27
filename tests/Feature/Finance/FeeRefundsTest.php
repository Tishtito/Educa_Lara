<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Ledger\LineBalances;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeeRefund;
use App\Domain\People\Models\Role;
use App\Domain\People\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\FeePaymentFixture;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** Giving back prepayments, unidentified money and deposits, and using a deposit for fees. */
class FeeRefundsTest extends TestCase
{
    use FeePaymentFixture;
    use FinanceFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    private function ask(array $data): TestResponse
    {
        return $this->as($this->admin)->postJson('/api/finance/refunds', $data + ['destination' => 'paid_out', 'reason' => 'Left the school']);
    }

    private function refuseApproval(int $refundId): void
    {
        try {
            $this->approve(ApprovalSubject::Refund, $refundId);
            $this->fail('The refund was approved.');
        } catch (FinanceRuleViolation) {
            $refund = FeeRefund::query()->findOrFail($refundId);
            $this->assertSame(['pending', null], [$refund->status->value, $refund->number]);
        }
    }

    public function test_a_prepayment_is_paid_back_from_the_oldest_money_first(): void
    {
        $student = $this->pupil();
        [$newer, $older] = [$this->pay(300, [[$student, 300]], '2026-03-05'), $this->pay(500, [[$student, 500]], '2026-02-05')];

        $this->ask(['source' => 'prepayment', 'student_id' => $student->id, 'amount' => 801])->assertConflict();
        $row = $this->ask(['source' => 'prepayment', 'student_id' => $student->id, 'amount' => 600.5, 'method' => 'mpesa', 'reference' => 'OUT1', 'paid_to' => 'Mary'])->assertCreated()->json('data');
        $this->assertSame(['pending', null, null, 600.5, 'Amani Test', 'Mary'], [$row['status'], $row['number'], $row['refunded_on'], $row['amount'], $row['student']['full_name'], $row['paid_to']]);
        $this->assertSame(800.0, $this->account($student)['prepaid']);
        $this->assertSame($student->id, FeeApproval::query()->sole()->student_id);

        // What is waiting counts for the next request.
        $this->ask(['source' => 'prepayment', 'student_id' => $student->id, 'amount' => 199.51])->assertConflict();
        $second = $this->ask(['source' => 'prepayment', 'student_id' => $student->id, 'amount' => 199.5])->assertCreated()->json('data.id');

        $this->approve(ApprovalSubject::Refund, $row['id']);
        $this->assertSame(199.5, $this->account($student)['prepaid']);
        $this->assertSame([$older->splits[0]->id => '500.00', $newer->splits[0]->id => '100.50'], FeeAllocation::query()->whereNotNull('fee_refund_id')->orderBy('id')->pluck('amount', 'fee_payment_split_id')->all());

        $list = $this->as($this->admin)->getJson("/api/finance/refunds?status=approved&student_id={$student->id}")->assertOk();
        $this->assertSame([1, 'RF-2026-00001', '2026-03-15', $this->admin->name], [$list->json('meta.total'), $list->json('data.0.number'), $list->json('data.0.refunded_on'), $list->json('data.0.approved_by')]);

        // A charge took the rest before the second was approved.
        $this->actingForSchool($this->school);
        $this->charge($student, [[$this->tuition, 100, '2026-01-31']]);
        $this->refuseApproval($second);
        $this->assertMoneyAddsUp();
        $this->reject(ApprovalSubject::Refund, $second);
        $this->assertSame('rejected', FeeRefund::query()->findOrFail($second)->status->value);
    }

    public function test_unidentified_money_is_sent_back(): void
    {
        $student = $this->pupil();
        $payment = $this->pay(1000, [[$student, 400]]);

        $this->ask(['source' => 'unidentified', 'fee_payment_id' => $payment->id, 'amount' => 601])->assertConflict();
        $id = $this->ask(['source' => 'unidentified', 'fee_payment_id' => $payment->id, 'amount' => 500])->assertCreated()->assertJsonPath('data.payment_number', $payment->number)->assertJsonPath('data.student', null)->json('data.id');
        $late = $this->ask(['source' => 'unidentified', 'fee_payment_id' => $payment->id, 'amount' => 100])->assertCreated()->json('data.id');
        $this->ask(['source' => 'unidentified', 'fee_payment_id' => $payment->id, 'amount' => 1])->assertConflict();
        $this->approve(ApprovalSubject::Refund, $id);

        $data = $this->as($this->admin)->getJson("/api/finance/payments/{$payment->id}")->json('data');
        $this->assertSame([100, null, null, 0, 'RF-2026-00001', 'Refunded'], [$data['unidentified'], $data['splits'][1]['student'], $data['splits'][1]['sponsor'], $data['splits'][1]['prepaid'], $data['splits'][1]['allocations'][0]['document_number'], $data['splits'][1]['allocations'][0]['description']]);
        $this->as($this->admin)->putJson("/api/finance/splits/{$data['splits'][1]['id']}/allocations", ['allocations' => []])->assertConflict();

        // The owner of the last 100 turned up before that refund was approved.
        $this->as($this->admin)->postJson("/api/finance/payments/{$payment->id}/splits", ['splits' => [['student_id' => $student->id, 'amount' => 100]]])->assertOk();
        $this->refuseApproval($late);
    }

    public function test_a_deposit_is_paid_out_once(): void
    {
        $student = $this->pupil();
        $trip = $this->category('Key deposit', FeeKind::RefundableDeposit, 4);
        $this->charge($student, [[$this->caution, 500, '2026-01-10'], [$trip, 200, '2026-01-11']]);
        $this->pay(700, [[$student, 700]]);
        $deposit = ['source' => 'deposit', 'student_id' => $student->id, 'fee_category_id' => $this->caution->id];

        $this->ask($deposit + ['amount' => 501])->assertConflict();
        $id = $this->ask($deposit + ['amount' => 500])->assertCreated()->assertJsonPath('data.category_name', 'Caution money')->json('data.id');
        $this->ask($deposit + ['amount' => 1])->assertConflict();
        $this->ask(['fee_category_id' => $trip->id, 'amount' => 200] + $deposit)->assertCreated();
        $this->approve(ApprovalSubject::Refund, $id);

        $account = $this->account($student);
        $this->assertSame([200.0, 0.0, 0.0], [$account['deposits_held'], $account['prepaid'], $account['outstanding']]);
        $this->ask($deposit + ['amount' => 1])->assertConflict();
    }

    public function test_a_deposit_used_for_fees_pays_fees_and_never_a_deposit(): void
    {
        $student = $this->pupil();
        // The deposit is half paid and is the oldest charge, so settling alone would send the money back to it.
        $deposit = $this->charge($student, [[$this->caution, 1000, '2026-01-10']])->lines[0];
        $this->pay(600, [[$student, 600]]);
        [$tuition, $transport] = $this->charge($student, [[$this->tuition, 300, '2026-02-10'], [$this->transport, 200, '2026-02-20']])->lines->all();
        $use = ['source' => 'deposit', 'destination' => 'fees', 'student_id' => $student->id, 'fee_category_id' => $this->caution->id];

        $this->ask($use + ['amount' => 501])->assertConflict();   // held, but only 500 is owed in fees
        $id = $this->ask($use + ['amount' => 400])->assertCreated()->json('data.id');
        $this->ask($use + ['amount' => 101])->assertConflict();
        $this->approve(ApprovalSubject::Refund, $id);

        $transfer = FeePayment::query()->findOrFail(FeeRefund::query()->findOrFail($id)->transfer_payment_id);
        $this->assertSame(['deposit_transfer', '400.00', 'RF-2026-00001', null], [$transfer->method->value, $transfer->amount, $transfer->reference, $transfer->reference_key]);

        $balances = app(LineBalances::class)->forStudents([$student->id]);
        $this->assertSame([40000, 0, 10000], [$balances[$deposit->id]->outstanding(), $balances[$tuition->id]->outstanding(), $balances[$transport->id]->outstanding()]);
        $this->assertSame([200.0, 0.0], [$this->account($student)['deposits_held'], $this->account($student)['prepaid']]);

        $split = $transfer->splits()->sole()->id;

        // Not money received, and it stays on the fees.
        $this->as($this->admin)->getJson('/api/finance/payments')->assertJsonPath('meta.totals.received', 600);
        $this->as($this->admin)->putJson("/api/finance/splits/{$split}/allocations", ['allocations' => []])->assertConflict();
    }

    public function test_what_a_sponsor_overpaid_is_seen_and_given_back_once(): void
    {
        $sponsor = $this->sponsor();
        $student = $this->pupil();
        $this->sponsored($sponsor, $this->charge($student, [[$this->tuition, 5000, '2026-01-31']])->lines[0], 1000);
        foreach (['A1' => 1300, 'A2' => 200] as $reference => $amount) {
            $this->record(['payer_type' => 'sponsor', 'fee_sponsor_id' => $sponsor->id, 'method' => 'bank', 'reference' => $reference, 'amount' => $amount])->assertCreated();
        }
        $held = fn () => (float) $this->as($this->admin)->getJson("/api/finance/sponsors/{$sponsor->id}")->assertOk()->json('data.held');
        $this->assertSame(500.0, $held());

        $ask = fn (int $amount) => $this->as($this->admin)->postJson('/api/finance/refunds', ['source' => 'sponsor', 'destination' => 'paid_out', 'fee_sponsor_id' => $sponsor->id, 'amount' => $amount, 'reason' => 'Overpaid']);
        $ask(501)->assertConflict();
        $refund = $ask(400)->assertCreated()->assertJsonPath('data.sponsor.id', $sponsor->id)->assertJsonPath('data.student', null)->json('data.id');
        $ask(101)->assertConflict();   // the 400 waiting counts
        $this->assertEquals(400, $this->getJson("/api/finance/sponsors/{$sponsor->id}")->json('data.refunds_waiting'));
        $this->actingForSchool($this->school);
        $this->pay(5);
        $this->getJson("/api/finance/payments?fee_sponsor_id={$sponsor->id}")->assertJsonCount(2, 'data');
        $this->approve(ApprovalSubject::Refund, $refund);
        $this->assertSame(100.0, $held());
        $ask(101)->assertConflict();
        $this->assertSame(4000.0, $this->account($student)['outstanding'], 'The family is not touched.');
    }

    public function test_a_waiting_refund_is_shown_on_the_account(): void
    {
        $student = $this->pupil();
        $this->pay(500, [[$student, 500]]);
        $this->as($this->admin)->postJson('/api/finance/refunds', ['source' => 'prepayment', 'destination' => 'paid_out', 'student_id' => $student->id, 'amount' => 300, 'reason' => 'Overpaid'])->assertCreated();
        $waiting = $this->getJson("/api/finance/students/{$student->id}/account")->assertOk()->json('data.pending_refunds');
        $this->assertEquals([['prepayment', 300]], array_map(fn ($r) => [$r['source'], $r['amount']], $waiting));
    }

    public function test_the_request_must_make_sense(): void
    {
        $student = $this->pupil();
        foreach ([
            'destination' => ['source' => 'prepayment', 'destination' => 'fees', 'student_id' => $student->id],
            'student_id' => ['source' => 'prepayment'],
            'fee_payment_id' => ['source' => 'unidentified'],
            'fee_category_id' => ['source' => 'deposit', 'student_id' => $student->id, 'fee_category_id' => $this->tuition->id],
            'method' => ['source' => 'prepayment', 'student_id' => $student->id, 'method' => 'opening'],
        ] as $field => $data) {
            $this->ask($data + ['amount' => 1])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }

    public function test_another_schools_money_cannot_be_refunded(): void
    {
        $payment = $this->pay(100);
        $other = $this->financeSchool('Riverside');
        $stranger = User::factory()->withRole(Role::SCHOOL_ADMIN)->create(['school_id' => $other->id]);

        $this->as($stranger)->postJson('/api/finance/refunds', ['source' => 'unidentified', 'destination' => 'paid_out', 'fee_payment_id' => $payment->id, 'amount' => 1, 'reason' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('fee_payment_id');
    }
}
