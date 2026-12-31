<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Awards\AwardApplier;
use App\Domain\Finance\Enums\Funding;
use App\Domain\Finance\Ledger\LineBalances;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeAwardApplication;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Models\FeeScheme;
use App\Domain\Finance\Models\FeeSponsor;
use App\Domain\People\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingFixture;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** Schemes, sponsors and awards. */
class FeeAwardsTest extends TestCase
{
    use BillingFixture;
    use FinanceFixture;
    use RefreshDatabase;

    private FeeScheme $bursary;

    private FeeScheme $sponsored;

    private FeeSponsor $sponsor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
        $this->bursary = FeeScheme::query()->create(['school_id' => $this->school->id, 'name' => 'Bursary', 'funding' => Funding::School]);
        $this->sponsored = FeeScheme::query()->create(['school_id' => $this->school->id, 'name' => 'Donor', 'funding' => Funding::Sponsor]);
        $this->sponsor = FeeSponsor::query()->create(['school_id' => $this->school->id, 'name' => 'Test Foundation']);
    }

    private function award(Student $student, string $type, int|float $value, array $extra = []): TestResponse
    {
        return $this->as($this->admin)->postJson('/api/finance/awards', $extra + [
            'student_id' => $student->id, 'fee_scheme_id' => $this->bursary->id, 'academic_year_id' => $this->year->id, 'value_type' => $type, 'value' => $value, 'reason' => 'Need',
        ]);
    }

    private function sponsoring(): array
    {
        return ['fee_scheme_id' => $this->sponsored->id, 'fee_sponsor_id' => $this->sponsor->id];
    }

    public function test_schemes_and_the_starter_list(): void
    {
        $this->as($this->admin)->postJson('/api/finance/schemes/starter')->assertOk()->assertJsonPath('data.added', 6);
        $this->postJson('/api/finance/schemes/starter')->assertJsonPath('data.added', 0);
        $this->postJson('/api/finance/schemes', ['name' => 'Bursary', 'funding' => 'school'])->assertStatus(422);
        $id = $this->postJson('/api/finance/schemes', ['name' => 'Sports', 'funding' => 'school'])->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
        $this->patchJson("/api/finance/schemes/{$id}", ['funding' => 'sponsor', 'is_active' => false])->assertOk()->assertJsonPath('data.funding', 'sponsor');
        $this->deleteJson("/api/finance/schemes/{$id}")->assertOk();

        $this->award($this->pupil(), 'percent', 10)->assertCreated();
        $this->deleteJson("/api/finance/schemes/{$this->bursary->id}")->assertStatus(409);
        $this->patchJson("/api/finance/schemes/{$this->bursary->id}", ['funding' => 'sponsor'])->assertStatus(409);
        $this->assertTrue(collect($this->getJson('/api/finance/schemes')->json('data'))->firstWhere('name', 'Bursary')['in_use']);
    }

    public function test_an_award_waits_for_approval_and_is_applied_by_the_run_as_previewed(): void
    {
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 1000], ['category' => $this->transport, 'amount' => 500], ['category' => $this->caution, 'amount' => 300]]);
        $student = $this->pupil();
        $this->award($student, 'percent', 50)->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->award($student, 'fixed', 200, ['category_ids' => [$this->transport->id]])->assertCreated()->assertJsonPath('data.categories.0.name', 'Transport');
        $this->assertEquals(0, $this->preview()['rows'][0]['aid']);
        $this->assertSame('Bursary for Amani Test: 50%, all of 2026', FeeApproval::query()->orderBy('id')->first()->title);

        $this->approveAll();
        $row = $this->preview()['rows'][0];
        $this->assertEquals([1800, 950], [$row['total'], $row['aid']]);

        $this->invoiceRun()->assertStatus(202);
        $this->assertEquals([950, 850], [$this->account($student)['aid'], $this->account($student)['outstanding']], 'The deposit is never covered.');
        $this->as($this->admin)->getJson("/api/finance/awards?student_id={$student->id}&status=approved")->assertOk()->assertJsonPath('data.1.applied_total', 750)->assertJsonPath('data.0.approved_by', $this->admin->name);
    }

    public function test_awards_together_never_cover_more_than_the_charge(): void
    {
        $student = $this->pupil();
        $invoice = $this->charge($student, [[$this->tuition, 1000, '2026-01-31'], [$this->transport, 500, '2026-02-28']]);
        $this->award($student, 'percent', 80, ['category_ids' => [$this->tuition->id]]);
        $this->award($student, 'fixed', 600);
        $this->award($student, 'percent', 100);
        $this->approveAll();

        $balances = app(LineBalances::class)->forStudents([$student->id]);
        $this->assertSame([0, 0], [$balances[$invoice->lines[0]->id]->outstanding(), $balances[$invoice->lines[1]->id]->outstanding()]);
        // 800 of tuition; then 200 and 400 in due order; then the last 100.
        $this->assertSame(['800.00', '200.00', '400.00', '100.00'], FeeAwardApplication::query()->orderBy('id')->pluck('amount')->all());
    }

    public function test_an_award_on_a_paid_invoice_frees_the_money_and_is_not_applied_twice(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->tuition, 1000, '2026-01-31']]);
        $this->pay(1000, [[$student, 1000]]);
        $this->award($student, 'percent', 40);
        $this->approveAll();
        $this->assertEquals([400, 600, 0, 400], [$this->account($student)['aid'], $this->account($student)['paid'], $this->account($student)['outstanding'], $this->account($student)['prepaid']]);

        $award = FeeAward::query()->sole();
        app(AwardApplier::class)->applyToIssued($award);
        $this->assertSame(1, FeeAwardApplication::query()->count());
    }

    public function test_an_award_covers_its_own_term_and_ending_it_changes_only_new_invoices(): void
    {
        $student = $this->pupil();
        $this->charge($student, [[$this->tuition, 1000, '2026-01-31']]);
        $this->charge($student, [[$this->tuition, 1000, '2026-05-31']], '2026-03-10', term: $this->terms[2]);
        $id = $this->award($student, 'fixed', 100, ['term_id' => $this->terms[2]->id])->json('data.id');
        $this->as($this->admin)->postJson("/api/finance/awards/{$id}/end", ['reason' => 'x'])->assertStatus(409);
        $yearly = $this->award($student, 'fixed', 30)->json('data.id');
        $this->approveAll();
        $this->assertSame(['100.00', '30.00', '30.00'], FeeAwardApplication::query()->orderBy('id')->pluck('amount')->all(), 'A fixed award is for each term.');

        $this->as($this->admin)->postJson("/api/finance/awards/{$yearly}/end", ['reason' => 'Left the club'])->assertOk()->assertJsonPath('data.status', 'ended')->assertJsonPath('data.applied_total', 60);
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 500, 'term_id' => $this->terms[3]->id]]);
        $this->invoiceRun(['term_id' => $this->terms[3]->id])->assertStatus(202)->assertJsonPath('data.invoices_count', 1);
        $this->assertEquals(160, $this->account($student)['aid']);
    }

    public function test_a_sponsored_award_moves_the_debt_to_the_sponsor(): void
    {
        $student = $this->pupil();
        $line = $this->charge($student, [[$this->tuition, 1000, '2026-01-31']])->lines[0];
        $this->award($student, 'percent', 60, ['fee_scheme_id' => $this->sponsored->id])->assertStatus(422)->assertJsonValidationErrors('fee_sponsor_id');
        $this->award($student, 'percent', 60, ['fee_sponsor_id' => $this->sponsor->id])->assertStatus(422);
        $this->award($student, 'percent', 60, $this->sponsoring())->assertCreated();
        $this->approveAll();
        $this->assertEquals([0, 600, 400], [$this->account($student)['aid'], $this->account($student)['sponsored'], $this->account($student)['outstanding']]);

        $application = FeeAwardApplication::query()->sole();
        $payment = FeePayment::query()->create(['school_id' => $this->school->id, 'number' => 'RCT-X', 'payer_type' => 'sponsor', 'fee_sponsor_id' => $this->sponsor->id, 'method' => 'bank', 'amount' => 500, 'received_on' => '2026-03-15']);
        $split = FeePaymentSplit::query()->create(['school_id' => $this->school->id, 'fee_payment_id' => $payment->id, 'fee_sponsor_id' => $this->sponsor->id, 'amount' => 500, 'split_on' => '2026-03-15']);
        FeeAllocation::query()->create(['school_id' => $this->school->id, 'fee_payment_split_id' => $split->id, 'fee_award_application_id' => $application->id, 'amount' => 500, 'allocated_on' => '2026-03-15']);

        $this->as($this->admin)->getJson("/api/finance/sponsors/{$this->sponsor->id}")->assertOk()
            ->assertJsonPath('data.owed', 600)->assertJsonPath('data.paid', 500)->assertJsonPath('data.balance', 100)
            ->assertJsonPath('data.applications.0.paid', 500)->assertJsonPath('data.applications.0.scheme', 'Donor')->assertJsonPath('data.applications.0.student.id', $student->id);
        $this->deleteJson("/api/finance/sponsors/{$this->sponsor->id}")->assertStatus(409);

        // The charge is credited down to 300: the sponsor owes no more than that, and keeps the rest of their money.
        $this->postJson('/api/finance/notes', ['type' => 'credit_note', 'student_id' => $student->id, 'reason' => 'Left early', 'lines' => [['against_line_id' => $line->id, 'amount' => 700]]])->assertCreated();
        $this->approveAll();
        $this->assertEquals([300, 0, 0], [$this->account($student)['sponsored'], $this->account($student)['outstanding'], $this->account($student)['prepaid']]);
        $this->as($this->admin)->getJson('/api/finance/sponsors')->assertJsonPath('data.0.owed', 300)->assertJsonPath('data.0.paid', 300)->assertJsonPath('data.0.balance', 0);
    }

    public function test_a_percentage_follows_a_corrected_price_both_ways(): void
    {
        $first = $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 1000]]);
        $student = $this->pupil();
        $this->award($student, 'percent', 50);
        $this->approveAll();
        $this->invoiceRun()->assertStatus(202);
        $adjust = ['term_id' => $this->terms[1]->id, 'student_ids' => [$student->id], 'reason' => 'New fees'];
        $key = $first->items[0]->item_key;

        $second = $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 1400, 'item_key' => $key]], $first);
        $this->as($this->admin)->postJson('/api/finance/invoice-runs/adjust', $adjust)->assertCreated();
        $this->approveAll();
        $this->assertEquals([700, 700], [$this->account($student)['aid'], $this->account($student)['outstanding']]);

        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 800, 'item_key' => $key]], $second);
        $this->as($this->admin)->postJson('/api/finance/invoice-runs/adjust', $adjust)->assertCreated();
        $this->approveAll();
        $this->assertEquals([400, 400], [$this->account($student)['aid'], $this->account($student)['outstanding']]);
    }

    public function test_input_is_checked_within_the_school(): void
    {
        $student = $this->pupil();
        $this->award($student, 'percent', 100.01)->assertStatus(422);
        $this->award($student, 'fixed', 0)->assertStatus(422);
        $this->award($student, 'percent', 10, ['category_ids' => [$this->caution->id]])->assertStatus(422);
        $this->bursary->update(['is_active' => false]);
        $this->award($student, 'percent', 10)->assertStatus(409);

        $other = $this->financeSchool('Riverside');
        $theirs = $this->tenancy()->asSchool($other, fn () => FeeScheme::query()->create(['school_id' => $other->id, 'name' => 'Theirs', 'funding' => Funding::School]));
        $this->award($student, 'percent', 10, ['fee_scheme_id' => $theirs->id])->assertStatus(422);
        $this->patchJson("/api/finance/schemes/{$theirs->id}", ['name' => 'Mine'])->assertNotFound();
        $this->assertCount(2, $this->getJson('/api/finance/schemes')->json('data'));
    }
}
