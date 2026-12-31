<?php

declare(strict_types=1);

namespace App\Domain\Finance\Payments;

use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Enums\ApprovalSubject;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Models\FeeRefund;
use App\Domain\People\Models\Student;
use Illuminate\Database\Eloquent\Collection;

/** The JSON shapes of payments and refunds in docs/finance.md. */
class PaymentPresenter
{
    /**
     * @param  Collection<int, FeePayment>  $payments
     * @return list<array<string, mixed>>
     */
    public function rows(Collection $payments): array
    {
        $payments->loadMissing(['splits.student', 'recorder']);
        $pending = FeeApproval::query()->where('subject_type', ApprovalSubject::Reversal)->where('status', ApprovalStatus::Pending)
            ->whereIn('subject_id', $payments->modelKeys())->pluck('subject_id')->flip();

        return $payments->map(fn (FeePayment $p) => [
            'id' => $p->id,
            'number' => $p->number,
            'payer_type' => $p->payer_type->value,
            'payer_name' => $p->payer_name,
            'payer_phone' => $p->payer_phone,
            'method' => $p->method->value,
            'reference' => $p->reference,
            'amount' => Money::json(Money::cents($p->amount)),
            'received_on' => $p->received_on->toDateString(),
            'status' => $p->status->value,
            'unidentified' => Money::json($this->unidentified($p)),
            // Every split, so a reversed payment still shows whose it was.
            'students' => $p->splits->pluck('student.full_name')->filter()->unique()->values()->all(),
            'recorded_by' => $p->recorder?->name,
            'reversal_pending' => $pending->has($p->id),
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    public function detail(FeePayment $payment): array
    {
        $payment = $this->loaded($payment);

        return $this->rows($payment->newCollection([$payment]))[0] + [
            'notes' => $payment->notes,
            'reversed_on' => $payment->reversed_on?->toDateString(),
            'reversal_reason' => $payment->reversal_reason,
            'splits' => $payment->splits->map(fn (FeePaymentSplit $s) => [
                'id' => $s->id,
                'student' => self::student($s->student),
                'sponsor' => $s->sponsor ? ['id' => $s->sponsor->id, 'name' => $s->sponsor->name] : null,
                'amount' => Money::json(Money::cents($s->amount)),
                'prepaid' => Money::json(self::unused($s)),
                'allocations' => $s->allocations->map(fn (FeeAllocation $a) => [
                    'id' => $a->id,
                    'line_id' => $a->fee_document_line_id,
                    'application_id' => $a->fee_award_application_id,
                    'refund_id' => $a->fee_refund_id,
                    'document_number' => self::documentNumber($a),
                    'description' => self::description($a),
                    'amount' => Money::json(Money::cents($a->amount)),
                    'allocated_on' => $a->allocated_on->toDateString(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** The payment read again, with everything its page or receipt shows; allocations are the active ones only. */
    public function loaded(FeePayment $payment): FeePayment
    {
        return FeePayment::query()->with([
            'recorder',
            'splits' => fn ($q) => $q->orderBy('id'),
            'splits.student.enrolments.schoolClass',
            'splits.student.enrolments.academicYear',
            'splits.sponsor',
            'splits.allocations' => fn ($q) => $q->whereNull('reversed_on')->orderBy('id'),
            'splits.allocations.line.document',
            'splits.allocations.awardApplication.line.document',
            'splits.allocations.awardApplication.student',
            'splits.allocations.refund',
        ])->findOrFail($payment->id);
    }

    /**
     * @param  Collection<int, FeeRefund>  $refunds
     * @return list<array<string, mixed>>
     */
    public function refunds(Collection $refunds): array
    {
        $refunds->loadMissing(['student.enrolments.schoolClass', 'student.enrolments.academicYear', 'category', 'sponsor', 'payment', 'creator', 'approver']);

        return $refunds->map(fn (FeeRefund $r) => [
            'id' => $r->id,
            'number' => $r->number,
            'source' => $r->source->value,
            'destination' => $r->destination->value,
            'student' => self::student($r->student),
            'sponsor' => $r->sponsor ? ['id' => $r->sponsor->id, 'name' => $r->sponsor->name] : null,
            'category_name' => $r->category?->name,
            'payment_number' => $r->payment?->number,
            'amount' => Money::json(Money::cents($r->amount)),
            'method' => $r->method,
            'reference' => $r->reference,
            'paid_to' => $r->paid_to,
            'reason' => $r->reason,
            'status' => $r->status->value,
            'refunded_on' => $r->refunded_on?->toDateString(),
            'created_by' => $r->creator?->name,
            'approved_by' => $r->approver?->name,
        ])->values()->all();
    }

    /** @return array{id: int, full_name: string, assessment_no: ?string, class_name: ?string}|null */
    public static function student(?Student $student): ?array
    {
        if ($student === null) {
            return null;
        }

        // This year's class, or the last one of a pupil who has left.
        $enrolment = $student->enrolments->sortByDesc(fn ($e) => [(bool) $e->academicYear?->is_current, $e->academic_year_id])->first();

        return [
            'id' => $student->id,
            'full_name' => $student->full_name,
            'assessment_no' => $student->assessment_no,
            'class_name' => $enrolment?->schoolClass?->name,
        ];
    }

    /** In cents; needs the split's active allocations loaded. */
    public static function unused(FeePaymentSplit $split): int
    {
        return $split->reversed_on !== null ? 0
            : Money::cents($split->amount) - (int) $split->allocations->sum(fn (FeeAllocation $a) => Money::cents($a->amount));
    }

    public static function documentNumber(FeeAllocation $allocation): ?string
    {
        return $allocation->line?->document?->number ?? $allocation->awardApplication?->line?->document?->number ?? $allocation->refund?->number;
    }

    public static function description(FeeAllocation $allocation): string
    {
        return match (true) {
            $allocation->line !== null => $allocation->line->description,
            $allocation->awardApplication !== null => $allocation->awardApplication->line->description.' for '.$allocation->awardApplication->student->full_name,
            default => 'Refunded',
        };
    }

    private function unidentified(FeePayment $payment): int
    {
        return $payment->status !== PaymentStatus::Recorded ? 0
            : Money::cents($payment->amount) - (int) $payment->splits->whereNull('reversed_on')->sum(fn (FeePaymentSplit $s) => Money::cents($s->amount));
    }
}
