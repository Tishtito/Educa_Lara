<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Payments\ReceiptPage;
use App\Domain\People\Models\Role;
use App\Domain\People\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FeePaymentFixture;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** Recording money, sharing it between pupils and sponsors, and reading it back. */
class FeePaymentsTest extends TestCase
{
    use FeePaymentFixture;
    use FinanceFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    public function test_a_part_payment_then_one_in_advance(): void
    {
        $guardian = $this->guardian('Mary Parent', '0712000001');
        $student = $this->pupil(guardian: $guardian);
        $this->charge($student, [[$this->tuition, 5000, '2026-01-31'], [$this->transport, 2000, '2026-01-31']]);

        $data = $this->record(['payer_type' => 'guardian', 'guardian_id' => $guardian->id, 'amount' => 6000.5, 'splits' => [['student_id' => $student->id, 'amount' => 6000.5]]])
            ->assertCreated()->json('data');
        $this->assertSame(['RCT-2026-00001', 'Mary Parent', '0712000001', 6000.5, 0, ['Amani Test'], $this->admin->name, false], [
            $data['number'], $data['payer_name'], $data['payer_phone'], $data['amount'], $data['unidentified'], $data['students'], $data['recorded_by'], $data['reversal_pending'],
        ]);
        $this->assertSame([['Tuition', 5000], ['Transport', 1000.5]], array_map(fn ($a) => [$a['description'], $a['amount']], $data['splits'][0]['allocations']));
        $this->assertSame(999.5, $this->account($student)['outstanding']);

        $data = $this->record(['amount' => 3000, 'splits' => [['student_id' => $student->id, 'amount' => 3000]]])->assertCreated()->json('data');
        $this->assertSame([2000.5, 'RCT-2026-00002'], [$data['splits'][0]['prepaid'], $data['number']]);
        $this->assertSame([0.0, 2000.5], [$this->account($student)['outstanding'], $this->account($student)['prepaid']]);
    }

    public function test_one_payment_for_several_pupils_with_hand_picked_charges(): void
    {
        [$a, $b] = [$this->pupil(), $this->pupil('Baraka')];
        [$tuition, $transport] = $this->charge($a, [[$this->tuition, 1000, '2026-01-31'], [$this->transport, 1000, '2026-02-28']])->lines->all();
        $this->charge($b, [[$this->tuition, 400, '2026-01-31']]);

        // Listed out of id order; the newer charge is chosen by hand, the rest settles itself.
        $data = $this->record(['amount' => 2000, 'payer_name' => 'An Uncle', 'splits' => [
            ['student_id' => $b->id, 'amount' => 500],
            ['student_id' => $a->id, 'amount' => 1200, 'allocations' => [['line_id' => $transport->id, 'amount' => 900]]],
        ]])->assertCreated()->json('data');

        $this->assertSame([300, ['Baraka Test', 'Amani Test']], [$data['unidentified'], $data['students']]);
        $this->assertSame([[$transport->id, 900], [$tuition->id, 300]], array_map(fn ($x) => [$x['line_id'], $x['amount']], $data['splits'][1]['allocations']));
        $this->assertSame([100.0, 800.0], [$this->account($b)['prepaid'], $this->account($a)['outstanding']]);
    }

    public function test_bad_input_is_refused_and_nothing_is_saved(): void
    {
        $student = $this->pupil();
        $line = $this->charge($student, [[$this->tuition, 100, '2026-01-31']])->lines[0];
        $share = fn ($amount, array $more = []) => ['splits' => [['student_id' => $student->id, 'amount' => $amount] + $more]];

        foreach ([
            'splits' => ['amount' => 100] + $share(100.01),
            'splits.0.allocations' => ['amount' => 100] + $share(50, ['allocations' => [['line_id' => $line->id, 'amount' => 60]]]),
            'received_on' => ['amount' => 100, 'received_on' => '2026-03-16'],
            'method' => ['amount' => 100, 'method' => 'opening'],
            'amount' => ['amount' => 0],
            'splits.0.amount' => ['amount' => 100] + $share(10.005),
            'fee_sponsor_id' => ['amount' => 100, 'payer_type' => 'sponsor'],
            'payer_name' => ['amount' => 100, 'payer_type' => 'guardian'],
            'sponsor_allocations' => ['amount' => 100, 'sponsor_allocations' => [['application_id' => 1, 'amount' => 1]]],
        ] as $field => $data) {
            $this->record($data)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        foreach (['1e3', '.5', '-5', '10.555', 1e15] as $amount) {
            $this->record(['amount' => $amount])->assertUnprocessable()->assertJsonValidationErrors('amount');
        }

        // More than is owed on the charge chosen: well-formed, but refused, and the receipt number is given back.
        $this->record(['amount' => 200] + $share(200, ['allocations' => [['line_id' => $line->id, 'amount' => 150]]]))->assertConflict();
        $this->actingForSchool($this->school);
        $this->assertSame(0, FeePayment::query()->count() + FeePaymentSplit::query()->count());
        $this->record(['amount' => 200])->assertCreated()->assertJsonPath('data.number', 'RCT-2026-00001');
    }

    public function test_today_is_the_schools_day(): void
    {
        $this->travelTo('2026-03-15 22:30:00');   // 01:30 on the 16th in Nairobi
        $this->record(['amount' => 1, 'received_on' => '2026-03-16'])->assertCreated();
        $this->record(['amount' => 1, 'received_on' => '2026-03-17'])->assertUnprocessable();
    }

    public function test_a_reference_is_recorded_once(): void
    {
        $this->record(['amount' => 100, 'method' => 'mpesa', 'reference' => 'qwe 123 rt'])->assertCreated()->assertJsonPath('data.reference', 'qwe 123 rt');
        $this->record(['amount' => 100, 'method' => 'mpesa', 'reference' => 'QWE123RT'])->assertUnprocessable()
            ->assertJsonPath('errors.reference.0', 'This reference is already recorded on receipt RCT-2026-00001 of 10 Mar 2026.');
        // The same payment on the bank's statement; a cheque's number is another matter.
        $this->record(['amount' => 100, 'method' => 'bank', 'reference' => 'QWE123RT'])->assertUnprocessable();
        $this->record(['amount' => 100, 'method' => 'cheque', 'reference' => 'QWE123RT'])->assertCreated();
        $this->record(['amount' => 100, 'method' => 'mpesa'])->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->as($this->admin)->getJson('/api/finance/payments?q=qwe123')->assertJsonCount(2, 'data');
        // No reference is not a reference.
        $this->record(['amount' => 100])->assertCreated();
        $this->record(['amount' => 100, 'reference' => ' '])->assertCreated();
    }

    public function test_a_form_sent_again_after_a_lost_connection_records_one_payment(): void
    {
        $student = $this->pupil();
        $line = $this->charge($student, [[$this->tuition, 50, '2026-01-31']])->lines[0];
        $form = ['client_key' => '3f0f3b9e-7d2a-4a55-9a0a-0d6f5a1c2b3d', 'amount' => 100, 'splits' => [['student_id' => $student->id, 'amount' => 100]]];
        $id = $this->record($form)->assertCreated()->json('data.id');
        $this->record($form)->assertOk()->assertJsonPath('data.id', $id);
        $this->record(['amount' => '100.00', 'notes' => null] + $form)->assertOk();   // the same, written differently
        // Changed before it was sent again: not silently dropped.
        foreach ([['amount' => 250], ['splits' => []], ['reference' => 'SLIP 9'], ['received_on' => '2026-03-09'], ['payer_name' => 'Somebody else'], ['payer_type' => 'guardian', 'guardian_id' => $this->guardian()->id], ['notes' => 'For May'],
            ['splits' => [['student_id' => $student->id, 'amount' => 100, 'allocations' => [['line_id' => $line->id, 'amount' => 10]]]]],
            ['payer_type' => 'sponsor', 'fee_sponsor_id' => $this->sponsor()->id]] as $change) {
            $this->record($change + $form)->assertConflict();
            $this->actingForSchool($this->school);
        }
        $this->record(['client_key' => '3f0f3b9e-7d2a-4a55-9a0a-0d6f5a1c2b3e'] + $form)->assertCreated();

        $this->assertSame(-150.0, $this->account($student)['balance']);
    }

    public function test_the_unique_index_answers_a_race_the_same_way(): void
    {
        // The slip is on file, but the check made before saving did not see it:
        // hidden from that first look, as another desk's unsaved row would be.
        $this->pay(100)->forceFill(['reference_key' => 'transfer:RACE1'])->save();
        $looks = 0;
        FeePayment::addGlobalScope('race', function ($query) use (&$looks): void {
            if ($looks++ === 0) {
                $query->whereRaw('1 = 0');
            }
        });

        try {
            $response = $this->record(['amount' => 100, 'method' => 'mpesa', 'reference' => 'race1']);
        } finally {
            $scopes = FeePayment::getAllGlobalScopes();
            unset($scopes[FeePayment::class]['race']);
            FeePayment::setAllGlobalScopes($scopes);
        }

        $response->assertUnprocessable()->assertJsonPath('errors.reference.0', 'This reference is already recorded on receipt RCT-2026-00001 of 1 Mar 2026.');
        $this->assertGreaterThan(1, $looks);
        $this->actingForSchool($this->school);
        $this->assertSame(1, FeePayment::query()->count());
    }

    public function test_unidentified_money_is_identified_later(): void
    {
        $student = $this->pupil();
        $line = $this->charge($student, [[$this->tuition, 1000, '2026-01-31']])->lines[0];
        $id = $this->record(['amount' => 1500, 'method' => 'bank', 'reference' => 'SLIP 9'])->assertCreated()->assertJsonPath('data.unidentified', 1500)->json('data.id');

        $list = $this->as($this->admin)->getJson('/api/finance/payments?unidentified=1')->assertOk();
        $this->assertSame([1, 1500], [$list->json('meta.total'), $list->json('meta.totals.unidentified')]);

        $split = fn ($amount) => $this->as($this->admin)->postJson("/api/finance/payments/{$id}/splits", ['splits' => [['student_id' => $student->id, 'amount' => $amount]]]);
        $split(1501)->assertConflict();
        $split(600)->assertOk()->assertJsonPath('data.unidentified', 900);
        $split(900)->assertOk()->assertJsonPath('data.unidentified', 0)->assertJsonPath('data.splits.1.prepaid', 500);
        $split(1)->assertConflict();

        // Until the day it was identified, reports still find it unidentified.
        $this->actingForSchool($this->school);
        $this->assertSame(['2026-03-15'], FeePaymentSplit::query()->get()->map(fn ($s) => $s->split_on->toDateString())->unique()->all());
        $this->assertSame(1000, (int) FeeAllocation::query()->where('fee_document_line_id', $line->id)->sum('amount'));
        $this->as($this->admin)->getJson('/api/finance/payments?unidentified=1')->assertJsonPath('meta.total', 0);
    }

    public function test_how_a_share_is_used_can_be_replaced(): void
    {
        $student = $this->pupil();
        $other = $this->pupil('Baraka');
        [$tuition, $transport] = $this->charge($student, [[$this->tuition, 1000, '2026-01-31'], [$this->transport, 1000, '2026-02-28']])->lines->all();
        $foreign = $this->charge($other, [[$this->tuition, 1000, '2026-01-31']])->lines[0];
        $split = $this->record(['amount' => 1000, 'splits' => [['student_id' => $student->id, 'amount' => 1000]]])->json('data.splits.0.id');

        $put = fn (array $allocations) => $this->as($this->admin)->putJson("/api/finance/splits/{$split}/allocations", ['allocations' => $allocations]);
        $used = fn ($response) => array_map(fn ($a) => [$a['line_id'], $a['amount']], $response->assertOk()->json('data.splits.0.allocations'));

        $this->assertSame([[$transport->id, 700], [$tuition->id, 300]], $used($put([['line_id' => $transport->id, 'amount' => 700]])));
        $put([['line_id' => $foreign->id, 'amount' => 1]])->assertConflict();
        $put([['line_id' => $transport->id, 'amount' => 1001]])->assertConflict();
        $this->assertSame([[$tuition->id, 1000]], $used($put([])));
    }

    public function test_a_sponsor_pays_the_oldest_awards_first_and_the_rest_is_held(): void
    {
        $sponsor = $this->sponsor();
        [$a, $b] = [$this->pupil(), $this->pupil('Baraka')];
        $new = $this->sponsored($sponsor, $this->charge($a, [[$this->tuition, 5000, '2026-01-31']])->lines[0], 3000, '2026-02-10');
        $old = $this->sponsored($sponsor, $this->charge($b, [[$this->tuition, 5000, '2026-01-31']])->lines[0], 1000, '2026-02-01');
        $elsewhere = $this->sponsored($this->sponsor('Church'), $this->charge($b, [[$this->tuition, 500, '2026-01-31']])->lines[0], 500);
        $pay = fn (array $data) => $this->record($data + ['payer_type' => 'sponsor', 'fee_sponsor_id' => $sponsor->id, 'method' => 'cheque', 'reference' => uniqid()]);
        $used = fn (array $split) => array_map(fn ($x) => [$x['application_id'], $x['amount']], $split['allocations']);

        $data = $pay(['amount' => 1500])->assertCreated()->json('data');
        $this->assertSame(['County Bursary', 0, ['id' => $sponsor->id, 'name' => 'County Bursary'], [[$old->id, 1000], [$new->id, 500]]],
            [$data['payer_name'], $data['unidentified'], $data['splits'][0]['sponsor'], $used($data['splits'][0])]);
        $this->assertSame(2000.0, $this->account($a)['outstanding'], 'The family owes what it owed before.');

        // Chosen by hand: the rest is held, not spread. Never more than is owed, never another sponsor's award.
        $pay(['amount' => 5000, 'sponsor_allocations' => [['application_id' => $new->id, 'amount' => 2501]]])->assertConflict();
        $pay(['amount' => 5000, 'sponsor_allocations' => [['application_id' => $elsewhere->id, 'amount' => 1]]])->assertUnprocessable();
        $pay(['amount' => 100, 'sponsor_allocations' => [['application_id' => $new->id, 'amount' => 101]]])->assertUnprocessable();
        $data = $pay(['amount' => 4000, 'splits' => [['student_id' => $a->id, 'amount' => 500]], 'sponsor_allocations' => [['application_id' => $new->id, 'amount' => 1000]]])->assertCreated()->json('data');
        $held = collect($data['splits'])->firstWhere('sponsor');
        $this->assertSame([3500, 2500, [[$new->id, 1000]]], [$held['amount'], $held['prepaid'], $used($held)]);
        $this->assertSame(1500.0, $this->account($a)['outstanding']);

        // Used again later: nothing listed pays the oldest still owed.
        $data = $this->as($this->admin)->putJson("/api/finance/splits/{$held['id']}/allocations", ['allocations' => []])->assertOk()->json('data');
        $this->assertSame([[$new->id, 2500]], $used(collect($data['splits'])->firstWhere('sponsor')));
    }

    public function test_the_list_filters_totals_and_does_not_query_per_row(): void
    {
        [$a, $b] = [$this->pupil(), $this->pupil('Baraka')];
        $this->pay(1000, [[$a, 1000]], '2026-02-01');
        $this->pay(500, [[$b, 300]], '2026-03-02');
        $this->pay(700, [[$a, 700]], '2026-03-03', PaymentMethod::Opening);
        $get = fn (string $query) => $this->as($this->admin)->getJson("/api/finance/payments?{$query}")->assertOk();

        $all = $get('');
        $this->assertSame([3, ['received' => 1500, 'unidentified' => 200]], [$all->json('meta.total'), $all->json('meta.totals')]);
        $this->assertSame(['received' => 500, 'unidentified' => 200], $get('from=2026-03-01&to=2026-03-02')->json('meta.totals'));
        $this->assertSame(2, $get("student_id={$a->id}")->json('meta.total'));
        $this->assertSame(1, $get('q=baraka')->json('meta.total'));
        $this->assertSame(1, $get('method=opening')->json('meta.total'));
        $this->assertSame([1, 3], [count($get('per_page=1')->json('data')), $get('per_page=1')->json('meta.last_page')]);
        $get('q=RCT-2026-00001')->assertJsonPath('data.0.number', 'RCT-2026-00001');

        $count = function () use ($get): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $get('');

            return count(DB::getQueryLog());
        };
        $before = $count();
        foreach (range(1, 5) as $i) {
            $this->actingForSchool($this->school);
            $this->pay(10, [[$this->pupil("Pupil {$i}"), 10]]);
        }
        $this->assertSame($before, $count());
    }

    public function test_the_account_of_a_pupil_who_has_left(): void
    {
        $guardian = $this->guardian('Mary Parent');
        $student = $this->pupil(guardian: $guardian);
        $this->charge($student, [[$this->tuition, 1000, '2026-01-31'], [$this->caution, 500, '2026-01-10'], [$this->transport, 300, '2026-04-30']]);
        $this->pay(600, [[$student, 600]]);
        $student->forceFill(['status' => 'transferred'])->save();

        $data = $this->as($this->admin)->getJson("/api/finance/students/{$student->id}/account")->assertOk()->json('data');
        $this->assertSame(['id' => $student->id, 'full_name' => 'Amani Test', 'assessment_no' => $student->assessment_no, 'class_name' => 'Grade A Blue'], $data['student']);
        $this->assertSame(['id' => $guardian->id, 'name' => 'Mary Parent', 'phone' => '0712000001', 'email' => null], $data['guardian']);
        $this->assertSame(['billed' => 1800, 'credited' => 0, 'aid' => 0, 'sponsored' => 0, 'paid' => 600, 'outstanding' => 1200, 'overdue' => 900, 'prepaid' => 0, 'balance' => 1200, 'deposits_held' => 500], $data['summary']);
        $this->assertSame([['Tuition', 1000, 900, '2026-01-31'], ['Transport', 300, 300, '2026-04-30']], array_map(fn ($l) => [$l['category_name'], $l['amount'], $l['outstanding'], $l['due_on']], $data['open_lines']));
        $this->assertSame([['fee_category_id' => $this->caution->id, 'name' => 'Caution money', 'held' => 500]], $data['deposits']);
    }

    public function test_the_receipt(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->tuition, 1000, '2026-01-31']]);
        $payment = $this->pay(1500, [[$student, 1200]]);

        $response = $this->as($this->admin)->get("/api/finance/payments/{$payment->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());

        $this->actingForSchool($this->school);
        $html = view('finance.receipt', ['page' => app(ReceiptPage::class)->build($payment), 'school' => $this->school])->render();
        foreach (['RCT-2026-00001', 'Test Payer', 'KES 1,500', 'INV-2026-00001', 'KES 1,000', 'Held in advance', 'KES 200 in credit', 'Not yet matched to a pupil: KES 300'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('REVERSED', $html);
    }

    public function test_permissions_and_other_schools(): void
    {
        $student = $this->pupil();
        $payment = $this->pay(100, [[$student, 50]]);
        $split = $payment->splits[0];
        $reader = $this->staffWith('view_finance');
        $writer = $this->staffWith('record_fee_payments');

        $reads = ['payments', "payments/{$payment->id}", "payments/{$payment->id}/pdf", "students/{$student->id}/account", 'refunds'];
        $writes = [['post', 'payments'], ['post', 'payments/import'], ['post', "payments/{$payment->id}/splits"], ['post', "payments/{$payment->id}/reversal"], ['put', "splits/{$split->id}/allocations"], ['post', 'refunds']];

        foreach ($reads as $path) {
            $this->as($reader)->getJson("/api/finance/{$path}")->assertOk();
            $this->as($writer)->getJson("/api/finance/{$path}")->assertForbidden();
        }
        foreach ($writes as [$verb, $path]) {
            $this->as($reader)->json($verb, "/api/finance/{$path}")->assertForbidden();
            $this->as($writer)->json($verb, "/api/finance/{$path}")->assertUnprocessable();
        }

        $other = $this->financeSchool('Riverside');
        $stranger = User::factory()->withRole(Role::SCHOOL_ADMIN)->create(['school_id' => $other->id]);
        foreach (array_slice($reads, 1, 3) as $path) {
            $this->as($stranger)->getJson("/api/finance/{$path}")->assertNotFound();
        }
        foreach ([$writes[2], $writes[3], $writes[4]] as [$verb, $path]) {
            $this->as($stranger)->json($verb, "/api/finance/{$path}", ['reason' => 'x', 'allocations' => []])->assertNotFound();
        }
        $this->as($stranger)->getJson('/api/finance/payments')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('meta.totals.received', 0);
        $this->as($stranger)->postJson('/api/finance/payments', ['payer_type' => 'other', 'method' => 'cash', 'received_on' => '2026-03-01', 'amount' => 10, 'splits' => [['student_id' => $student->id, 'amount' => 10]]])
            ->assertUnprocessable()->assertJsonValidationErrors('splits.0.student_id');
    }
}
