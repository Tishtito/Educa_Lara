<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeStructure;
use App\Domain\People\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingFixture;
use Tests\Support\FinanceFixture;
use Tests\TestCase;

/** Debit and credit notes, by hand and for differences with a new structure. */
class FeeNotesTest extends TestCase
{
    use BillingFixture;
    use FinanceFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFinance();
    }

    private function note(string $type, Student $student, array $lines): TestResponse
    {
        return $this->as($this->admin)->postJson('/api/finance/notes', ['type' => $type, 'student_id' => $student->id, 'reason' => 'Correction', 'lines' => $lines]);
    }

    public function test_a_note_counts_and_gets_its_number_only_when_approved(): void
    {
        $student = $this->pupil();
        $line = $this->charge($student, [[$this->tuition, 1000, '2026-01-31']])->lines[0];
        $this->pay(1000, [[$student, 1000]]);

        $id = $this->note('credit_note', $student, [['against_line_id' => $line->id, 'amount' => 400]])->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.number', null)->assertJsonPath('data.term_name', 'Term 1')->json('data.id');
        $this->assertEquals(0, $this->account($student)['credited']);

        // Rejected notes take no number.
        $rejected = $this->note('debit_note', $student, [['fee_category_id' => $this->tuition->id, 'description' => 'Broken window', 'amount' => 50, 'due_on' => '2026-03-31']])->json('data.id');
        $approval = FeeApproval::query()->where('subject_id', $rejected)->sole();
        $this->assertSame(['Debit note for Amani Test', '50.00', $student->id], [$approval->title, $approval->amount, $approval->student_id]);
        app(ApprovalService::class)->reject($approval, $this->admin, 'No');
        $this->note('debit_note', $student, [['fee_category_id' => $this->tuition->id, 'description' => 'Broken window', 'amount' => 60, 'due_on' => '2026-03-31']])->assertCreated();
        $this->approveAll();

        $credit = FeeDocument::query()->findOrFail($id);
        $this->assertSame(['CN-2026-00001', '2026-03-15'], [$credit->number, $credit->issued_on->toDateString()]);
        $this->assertSame([null, 'DN-2026-00001'], FeeDocument::query()->where('type', 'debit_note')->orderBy('id')->pluck('number')->all());
        $this->assertEquals([400, 0, 340], [$this->account($student)['credited'], $this->account($student)['outstanding'], $this->account($student)['prepaid']]);
    }

    public function test_a_charge_is_never_credited_for_more_than_it_is(): void
    {
        $student = $this->pupil();
        $line = $this->charge($student, [[$this->tuition, 1000, '2026-01-31']])->lines[0];
        $sibling = $this->charge($this->pupil('Baraka'), [[$this->tuition, 1000, '2026-01-31']])->lines[0];

        $this->note('credit_note', $student, [['against_line_id' => $line->id, 'amount' => 700]])->assertCreated();
        $this->note('credit_note', $student, [['against_line_id' => $line->id, 'amount' => 300.01]])->assertStatus(409)->assertJsonFragment(['message' => 'Only KES 300 of Tuition can still be credited, counting notes that are waiting for approval.']);
        $this->note('credit_note', $student, [['against_line_id' => $sibling->id, 'amount' => 1]])->assertStatus(409);

        // Issued by another way since: checked again on approval, and nothing is decided.
        $this->credit($line, 400);
        try {
            $this->approveAll();
            $this->fail('Approved a credit beyond the charge.');
        } catch (FinanceRuleViolation) {
            $this->assertSame('pending', FeeApproval::query()->sole()->status->value);
        }
    }

    /** @return array{0: Student, 1: FeeStructure} an invoiced pupil, and the structure's next version */
    private function changedFees(): array
    {
        $first = $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 1000], ['category' => $this->transport, 'amount' => 500]]);
        $student = $this->pupil();
        $this->invoiceRun()->assertStatus(202);
        [$tuition, $transport] = $first->items->all();

        return [$student, $this->structure($this->grade, [
            ['category' => $this->tuition, 'amount' => 1200, 'item_key' => $tuition->item_key],
            ['category' => $this->transport, 'amount' => 350, 'item_key' => $transport->item_key],
        ], $first)];
    }

    public function test_differences_become_notes_once(): void
    {
        [$student, $second] = $this->changedFees();
        $differences = $this->preview()['differences'];
        $this->assertCount(1, $differences);
        $this->assertEquals([1500, 1550], [$differences[0]['invoiced'], $differences[0]['now']]);
        $this->assertEquals([['description' => 'Tuition', 'from' => 1000, 'to' => 1200], ['description' => 'Transport', 'from' => 500, 'to' => 350]], $differences[0]['changes']);

        $body = ['term_id' => $this->terms[1]->id, 'student_ids' => [$student->id], 'reason' => 'New fees'];
        $this->as($this->admin)->postJson('/api/finance/invoice-runs/adjust', $body)->assertCreated()->assertJsonCount(2, 'data.notes');
        $this->assertSame([], $this->preview()['differences'], 'Waiting notes are not offered again.');
        $this->postJson('/api/finance/invoice-runs/adjust', $body)->assertStatus(409);

        $this->approveAll();
        $this->assertSame([], $this->preview()['differences']);
        $this->assertEquals(1550, $this->account($student)['outstanding']);
        $debit = FeeDocument::query()->where('type', 'debit_note')->with('lines')->sole();
        $this->assertSame('2026-03-15', $debit->lines[0]->due_on->toDateString(), 'Not overdue the day it is issued.');

        // Down again, below the invoice: the debit note is undone first, then the invoice.
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 900, 'item_key' => $second->items[0]->item_key]], $second);
        $this->postJson('/api/finance/invoice-runs/adjust', $body)->assertCreated()->assertJsonCount(1, 'data.notes');
        $this->approveAll();
        $this->assertEquals(900, $this->account($student)['outstanding']);
        $this->assertSame([], $this->preview()['differences']);
    }

    public function test_a_goodwill_credit_is_not_offered_back_as_a_charge(): void
    {
        $first = $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 1000]]);
        $student = $this->pupil();
        $this->invoiceRun()->assertStatus(202);
        $line = FeeDocument::query()->with('lines')->sole()->lines[0];
        $this->note('credit_note', $student, [['against_line_id' => $line->id, 'amount' => 800]])->assertCreated();
        $this->approveAll();
        $this->assertSame([], $this->preview()['differences']);

        // The price falls by more than is left: only what is left is credited, and then it is settled.
        $this->structure($this->grade, [['category' => $this->tuition, 'amount' => 600, 'item_key' => $first->items[0]->item_key]], $first);
        $this->as($this->admin)->postJson('/api/finance/invoice-runs/adjust', ['term_id' => $this->terms[1]->id, 'student_ids' => [$student->id], 'reason' => 'New fees'])->assertCreated();
        $this->approveAll();
        $this->assertEquals(0, $this->account($student)['outstanding']);
        $this->assertSame([], $this->preview()['differences']);
    }

    public function test_a_rejected_adjustment_is_offered_again(): void
    {
        [$student] = $this->changedFees();
        $this->as($this->admin)->postJson('/api/finance/invoice-runs/adjust', ['term_id' => $this->terms[1]->id, 'student_ids' => [$student->id], 'reason' => 'New fees'])->assertCreated();
        foreach (FeeApproval::query()->get() as $approval) {
            app(ApprovalService::class)->reject($approval, $this->admin, 'Not yet');
        }

        $this->assertCount(1, $this->preview()['differences']);
    }
}
