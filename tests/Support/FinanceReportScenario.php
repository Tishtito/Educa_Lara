<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeAwardApplication;
use App\Domain\Finance\Models\FeeCategory;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeeRefund;
use App\Domain\Finance\Models\FeeScheme;
use App\Domain\Finance\Models\FeeSponsor;
use App\Domain\Finance\Models\Guardian;
use App\Domain\People\Models\Student;

/** A bit of everything the ledger can hold, for the finance report tests. Use with FinanceFixture. */
trait FinanceReportScenario
{
    protected function award(FeeDocumentLine $line, int $amount, ?FeeSponsor $sponsor = null, string $on = '2026-01-05', ?string $reversedOn = null): FeeAwardApplication
    {
        $scheme = FeeScheme::query()->firstOrCreate(
            ['school_id' => $this->school->id, 'name' => $sponsor ? 'Bursary' : 'Sibling discount'],
            ['funding' => $sponsor ? 'sponsor' : 'school'],
        );
        $award = FeeAward::query()->create([
            'school_id' => $this->school->id, 'student_id' => $line->student_id, 'fee_scheme_id' => $scheme->id, 'fee_sponsor_id' => $sponsor?->id,
            'academic_year_id' => $this->year->id, 'value_type' => 'fixed', 'value' => $amount, 'status' => 'approved', 'reason' => 'Test',
        ]);

        return FeeAwardApplication::query()->create([
            'school_id' => $this->school->id, 'fee_award_id' => $award->id, 'fee_sponsor_id' => $sponsor?->id, 'student_id' => $line->student_id,
            'fee_document_line_id' => $line->id, 'amount' => $amount, 'applied_on' => $on, 'reversed_on' => $reversedOn,
        ]);
    }

    protected function sponsor(string $name = 'County Bursary Fund'): FeeSponsor
    {
        return FeeSponsor::query()->create(['school_id' => $this->school->id, 'name' => $name]);
    }

    /** What an approved reversal does. */
    protected function reversePayment(FeePayment $payment, string $on): void
    {
        foreach ($payment->splits as $split) {
            app(LedgerAllocator::class)->release($split, $on);
            $split->forceFill(['reversed_on' => $on])->save();
        }
        $payment->forceFill(['status' => 'reversed', 'reversed_on' => $on, 'reversal_reason' => 'Bounced'])->save();
    }

    protected function refund(array $attributes): FeeRefund
    {
        return FeeRefund::query()->create($attributes + [
            'school_id' => $this->school->id, 'number' => 'RF-'.uniqid(), 'destination' => 'paid_out', 'status' => 'approved', 'reason' => 'Test',
        ]);
    }

    /** Pays a prepayment back out of the payment's first split. */
    protected function refundPrepayment(FeePayment $payment, int $amount, string $on): void
    {
        $split = $payment->splits[0];
        $refund = $this->refund(['source' => 'prepayment', 'student_id' => $split->student_id, 'amount' => $amount, 'refunded_on' => $on]);
        FeeAllocation::query()->create([
            'school_id' => $this->school->id, 'fee_payment_split_id' => $split->id, 'fee_refund_id' => $refund->id, 'amount' => $amount, 'allocated_on' => $on,
        ]);
    }

    /** Uses part of a deposit for the pupil's fees. */
    protected function useDeposit(Student $student, FeeCategory $deposit, int $amount, string $on): void
    {
        $transfer = $this->pay($amount, [[$student, $amount]], $on, PaymentMethod::DepositTransfer);
        $this->refund([
            'source' => 'deposit', 'destination' => 'fees', 'student_id' => $student->id, 'fee_category_id' => $deposit->id,
            'transfer_payment_id' => $transfer->id, 'amount' => $amount, 'refunded_on' => $on,
        ]);
    }

    /**
     * Two siblings, one pupil without a guardian and one in another class, with
     * credits, awards, a sponsor, a reversal, refunds, deposits and prepayments.
     *
     * @return array{guardian: Guardian, students: list<Student>, sponsor: FeeSponsor}
     */
    protected function mixedSchool(): array
    {
        $guardian = $this->guardian('Asha Test', '0712000009', 'asha@example.test');
        $amani = $this->pupil('Amani', guardian: $guardian);
        $baraka = $this->pupil('Baraka', guardian: $guardian);
        $chege = $this->pupil('Chege');
        $dalia = $this->pupil('Dalia', $this->makeClass('Grade A Green'), $this->guardian('Second Parent', '0712000010'));
        $sponsor = $this->sponsor();

        // Amani: a debt from before, fees with a discount, a sponsor and a credit note, part paid.
        $this->charge($amani, [[null, 1500, '2025-08-31']], '2026-01-01', DocumentType::OpeningBalance);
        [$tuition, $transport] = $this->charge($amani, [[$this->tuition, '10000.50', '2026-01-31'], [$this->transport, 3000, '2026-02-28']])->lines->all();
        $this->award($tuition, 1000);
        $application = $this->award($tuition, 4000, $sponsor);
        $this->award($transport, 500, on: '2026-01-05', reversedOn: '2026-02-10');
        $this->pay(6000, [[$amani, 4000], [$baraka, 2000]], '2026-01-20', PaymentMethod::Mpesa);
        $this->credit($transport, 700, '2026-02-15');
        $this->charge($amani, [[$this->transport, 250, '2026-04-30']], '2026-03-02', DocumentType::DebitNote);

        // Baraka: pays ahead, gets some of it back; a cheque that bounced.
        $this->charge($baraka, [[$this->tuition, 1200, '2026-01-31']]);
        $this->refundPrepayment(FeePayment::query()->firstOrFail()->load(['splits' => fn ($q) => $q->where('student_id', $baraka->id)]), 300, '2026-02-20');
        $this->reversePayment($this->pay(5000, [[$baraka, 5000]], '2026-02-01', PaymentMethod::Cheque), '2026-02-12');

        // Chege: a deposit, half of it used for fees and some paid back.
        $this->charge($chege, [[$this->caution, 5000, '2026-01-31'], [$this->tuition, 8000, '2026-03-20']]);
        $this->pay(5000, [[$chege, 5000]], '2026-01-25');
        $this->useDeposit($chege, $this->caution, 2500, '2026-02-25');
        $this->refund(['source' => 'deposit', 'student_id' => $chege->id, 'fee_category_id' => $this->caution->id, 'amount' => 500, 'refunded_on' => '2026-03-01']);

        // Dalia: later terms, and a credit from last year.
        $this->pay(400, [[$dalia, 400]], '2026-01-01', PaymentMethod::Opening);
        $this->charge($dalia, [[$this->tuition, 9000, '2026-05-10']], '2026-03-10', term: $this->terms[2]);
        app(LedgerAllocator::class)->settle($dalia->id);

        // The sponsor pays part; one payment nobody has claimed.
        $paid = $this->pay(1500, on: '2026-03-05', method: PaymentMethod::Bank);
        $split = $paid->splits()->create(['school_id' => $this->school->id, 'fee_sponsor_id' => $sponsor->id, 'amount' => 1500, 'split_on' => '2026-03-05']);
        FeeAllocation::query()->create([
            'school_id' => $this->school->id, 'fee_payment_split_id' => $split->id, 'fee_award_application_id' => $application->id, 'amount' => 1500, 'allocated_on' => '2026-03-05',
        ]);
        $this->pay(777, on: '2026-03-06', method: PaymentMethod::Mpesa);

        return ['guardian' => $guardian, 'students' => [$amani, $baraka, $chege, $dalia], 'sponsor' => $sponsor];
    }
}
