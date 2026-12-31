<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Finance\Approvals\ApprovalService;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\StudentAccounts;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeAwardApplication;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Models\FeeScheme;
use App\Domain\Finance\Models\FeeSponsor;
use App\Domain\People\Models\Student;
use Illuminate\Testing\TestResponse;

/** Helpers for the payment tests, on top of FinanceFixture. Every test ends by checking that no money appeared or vanished. */
trait FeePaymentFixture
{
    protected function assertPostConditions(): void
    {
        $this->assertMoneyAddsUp();
        parent::assertPostConditions();
    }

    /** Every shilling of the standing payments is in exactly one place, and no split was ever used twice on one day. */
    protected function assertMoneyAddsUp(): void
    {
        $this->actingForSchool($this->school);
        $standing = FeePayment::query()->where('status', 'recorded')->get();
        $splits = FeePaymentSplit::query()->whereNull('reversed_on')->with('allocations')->get();
        $this->assertSame([], $splits->pluck('fee_payment_id')->diff($standing->modelKeys())->all(), 'A reversed payment still has active splits.');

        $active = FeeAllocation::query()->whereNull('reversed_on')->get();
        $this->assertSame([], $active->pluck('fee_payment_split_id')->diff($splits->modelKeys())->all(), 'A reversed split still has active allocations.');

        $sum = fn ($rows) => (int) $rows->sum(fn ($r) => Money::cents($r->amount));
        $free = fn ($rows) => (int) $rows->sum(fn ($s) => Money::cents($s->amount) - $sum($s->allocations->whereNull('reversed_on')));

        $this->assertSame($sum($standing), $sum($active->whereNotNull('fee_document_line_id'))
            + $sum($active->whereNotNull('fee_award_application_id'))
            + $sum($active->whereNotNull('fee_refund_id'))
            + $free($splits->whereNotNull('student_id'))
            + $free($splits->whereNotNull('fee_sponsor_id'))
            + $sum($standing) - $sum($splits), 'Money in is not money used, held and unidentified.');
        $this->assertSame(0, $free($splits->whereNull('student_id')->whereNull('fee_sponsor_id')), 'A refund split is not wholly refunded.');

        foreach ($standing as $payment) {
            $this->assertLessThanOrEqual(Money::cents($payment->amount), $sum($splits->where('fee_payment_id', $payment->id)));
        }

        foreach (FeePaymentSplit::query()->with('allocations')->get() as $split) {
            foreach (['2026-02-01', '2026-03-01', '2026-03-10', '2026-03-14', '2026-03-15', '2026-03-16', '2027-01-01'] as $day) {
                $used = $sum($split->allocations->filter(fn ($a) => $a->allocated_on->toDateString() <= $day && ($a->reversed_on === null || $a->reversed_on->toDateString() > $day)));
                $this->assertLessThanOrEqual(Money::cents($split->amount), $used, $day);
                $this->assertGreaterThanOrEqual(0, $used);
            }
        }
    }

    protected function record(array $data): TestResponse
    {
        return $this->as($this->admin)->postJson('/api/finance/payments', $data + ['payer_type' => 'other', 'method' => 'cash', 'received_on' => '2026-03-10']);
    }

    protected function approve(ApprovalSubject $type, int $subjectId): void
    {
        $this->actingForSchool($this->school);
        $approvals = app(ApprovalService::class);
        $approvals->approve($approvals->pending($type, $subjectId), $this->admin);
    }

    protected function reject(ApprovalSubject $type, int $subjectId): void
    {
        $this->actingForSchool($this->school);
        $approvals = app(ApprovalService::class);
        $approvals->reject($approvals->pending($type, $subjectId), $this->admin, 'Not now');
    }

    /** @return array<string, float> shillings */
    protected function account(Student $student): array
    {
        $this->actingForSchool($this->school);

        return array_map(fn (int $c) => (float) ($c / 100), app(StudentAccounts::class)->summary($student->id));
    }

    protected function sponsor(string $name = 'County Bursary'): FeeSponsor
    {
        return FeeSponsor::query()->create(['school_id' => $this->school->id, 'name' => $name, 'phone' => '0700000009']);
    }

    /** An approved award of a sponsor, already applied to one charge. */
    protected function sponsored(FeeSponsor $sponsor, FeeDocumentLine $line, int $amount, string $on = '2026-02-01'): FeeAwardApplication
    {
        $school = ['school_id' => $this->school->id];
        $scheme = FeeScheme::query()->firstOrCreate($school + ['name' => 'Bursary'], ['funding' => 'sponsor']);
        $award = FeeAward::query()->create($school + [
            'student_id' => $line->student_id, 'fee_scheme_id' => $scheme->id, 'fee_sponsor_id' => $sponsor->id, 'academic_year_id' => $this->year->id,
            'value_type' => 'fixed', 'value' => $amount, 'status' => 'approved', 'reason' => 'Test',
        ]);

        return FeeAwardApplication::query()->create($school + [
            'fee_award_id' => $award->id, 'fee_sponsor_id' => $sponsor->id, 'student_id' => $line->student_id, 'fee_document_line_id' => $line->id, 'amount' => $amount, 'applied_on' => $on,
        ]);
    }
}
