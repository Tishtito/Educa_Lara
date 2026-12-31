<?php

declare(strict_types=1);

namespace App\Domain\Finance\Repositories;

use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Enums\RefundDestination;
use App\Domain\Finance\Enums\RefundSource;
use App\Domain\Finance\Ledger\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything that moved pupils' balances, as dated debits and credits.
 *
 * Payments appear whole, by the pupil's split: how they are allocated moves
 * nothing between the family and the school. Adding every entry up gives what
 * StudentAccounts calls the balance; FeeStatementsTest holds the two equal.
 */
class StatementRepository
{
    public function __construct(private readonly int $schoolId) {}

    /**
     * @param  list<int>  $studentIds
     * @return Collection<int, array{student_id: int, date: string, type: string, reference: ?string, description: string, debit: int, credit: int}> in date order, in cents
     */
    public function entries(array $studentIds, string $to): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        // Appended in the order things are shown within one day; the sort is stable.
        return collect([
            ...$this->documents($studentIds, $to),
            ...$this->awards($studentIds, $to),
            ...$this->payments($studentIds, $to),
            ...$this->prepaymentRefunds($studentIds, $to),
            ...$this->depositRefunds($studentIds, $to),
        ])->filter(fn (array $e) => $e['date'] <= $to)->sortBy('date')->values();
    }

    private function documents(array $studentIds, string $to): array
    {
        return DB::table('fee_documents as d')
            ->leftJoin('terms as t', fn ($j) => $j->on('t.id', '=', 'd.term_id')->where('t.school_id', $this->schoolId))
            ->where('d.school_id', $this->schoolId)->whereIn('d.student_id', $studentIds)
            ->where('d.status', DocumentStatus::Issued->value)->where('d.issued_on', '<=', $to)
            ->orderByRaw('d.type = ?', [DocumentType::CreditNote->value])->orderBy('d.id')
            ->get(['d.student_id', 'd.type', 'd.number', 'd.total', 'd.issued_on', 'd.reason', 't.name as term_name'])
            ->map(function (object $d): array {
                $type = DocumentType::from($d->type);
                $description = match ($type) {
                    DocumentType::Invoice => $d->term_name ? "Fees for {$d->term_name}" : 'Fees',
                    DocumentType::OpeningBalance => 'Balance brought forward',
                    DocumentType::DebitNote => 'Debit note'.($d->reason ? ": {$d->reason}" : ''),
                    DocumentType::CreditNote => 'Credit note'.($d->reason ? ": {$d->reason}" : ''),
                };

                return $this->entry($d, $d->issued_on, $type->value, $d->number, $description, $d->total, $type->isCharge());
            })->all();
    }

    private function awards(array $studentIds, string $to): array
    {
        $rows = DB::table('fee_award_applications as ap')
            ->join('fee_document_lines as l', 'l.id', '=', 'ap.fee_document_line_id')
            ->join('fee_documents as d', 'd.id', '=', 'l.fee_document_id')
            ->join('fee_awards as w', 'w.id', '=', 'ap.fee_award_id')
            ->join('fee_schemes as sc', 'sc.id', '=', 'w.fee_scheme_id')
            ->leftJoin('fee_sponsors as sp', fn ($j) => $j->on('sp.id', '=', 'ap.fee_sponsor_id')->where('sp.school_id', $this->schoolId))
            ->where('ap.school_id', $this->schoolId)->where('l.school_id', $this->schoolId)->where('d.school_id', $this->schoolId)
            ->where('w.school_id', $this->schoolId)->where('sc.school_id', $this->schoolId)
            ->whereIn('ap.student_id', $studentIds)->where('ap.applied_on', '<=', $to)
            // Worked out again on the same day: it never counted.
            ->where(fn (Builder $q) => $q->whereNull('ap.reversed_on')->orWhereColumn('ap.reversed_on', '>', 'ap.applied_on'))
            // One entry per invoice, not one per line of it.
            ->groupBy('ap.student_id', 'ap.fee_award_id', 'ap.fee_sponsor_id', 'ap.applied_on', 'ap.reversed_on', 'd.id')
            ->orderByRaw('MIN(ap.id)')
            ->selectRaw('ap.student_id, ap.fee_sponsor_id, ap.applied_on, ap.reversed_on, MAX(d.number) as number, MAX(sc.name) as scheme, MAX(sp.name) as sponsor, SUM(ap.amount) as amount')
            ->get();

        $entries = [];
        foreach ($rows as $row) {
            $type = $row->fee_sponsor_id === null ? 'award' : 'sponsor';
            $what = $row->fee_sponsor_id === null ? $row->scheme : "{$row->scheme}, paid by {$row->sponsor}";
            $entries[] = $this->entry($row, $row->applied_on, $type, $row->number, $what, $row->amount, false);
            if ($row->reversed_on !== null) {
                $entries[] = $this->entry($row, $row->reversed_on, "{$type}_reversal", $row->number, "Withdrawn: {$what}", $row->amount, true);
            }
        }

        return $entries;
    }

    private function payments(array $studentIds, string $to): array
    {
        $rows = DB::table('fee_payment_splits as s')
            ->join('fee_payments as p', 'p.id', '=', 's.fee_payment_id')
            ->where('s.school_id', $this->schoolId)->where('p.school_id', $this->schoolId)
            ->whereIn('s.student_id', $studentIds)->where('s.split_on', '<=', $to)
            // Shared out again on the same day. A payment reversed on its own day is still shown: a receipt was given.
            ->where(fn (Builder $q) => $q->whereNull('s.reversed_on')->orWhereColumn('s.reversed_on', '>', 's.split_on')->orWhere('p.status', PaymentStatus::Reversed->value))
            ->orderBy('s.id')
            ->get(['s.student_id', 's.amount', 's.split_on', 's.reversed_on', 'p.number', 'p.method', 'p.reference', 'p.status', 'p.reversal_reason']);

        $entries = [];
        foreach ($rows as $row) {
            $method = PaymentMethod::from($row->method);
            [$type, $what] = match ($method) {
                PaymentMethod::Opening => ['opening_balance', 'Credit brought forward'],
                PaymentMethod::DepositTransfer => ['deposit_transfer', 'Deposit used for fees'],
                PaymentMethod::Mpesa => ['payment', 'Payment, M-Pesa'],
                PaymentMethod::Other => ['payment', 'Payment'],
                default => ['payment', 'Payment, '.$method->value],
            };
            $entries[] = $this->entry($row, $row->split_on, $type, $row->number, $what.($row->reference ? " {$row->reference}" : ''), $row->amount, false);

            if ($row->reversed_on !== null) {
                $why = $row->status === PaymentStatus::Reversed->value
                    ? 'Payment reversed'.($row->reversal_reason ? ": {$row->reversal_reason}" : '')
                    : 'Payment moved to another account';
                $entries[] = $this->entry($row, $row->reversed_on, 'reversal', $row->number, $why, $row->amount, true);
            }
        }

        return $entries;
    }

    /** Read from the allocations that took the money out of the pupil's prepayment. */
    private function prepaymentRefunds(array $studentIds, string $to): array
    {
        $rows = DB::table('fee_allocations as a')
            ->join('fee_payment_splits as s', 's.id', '=', 'a.fee_payment_split_id')
            ->join('fee_refunds as r', 'r.id', '=', 'a.fee_refund_id')
            ->where('a.school_id', $this->schoolId)->where('s.school_id', $this->schoolId)->where('r.school_id', $this->schoolId)
            ->whereIn('s.student_id', $studentIds)->where('a.allocated_on', '<=', $to)
            ->groupBy('s.student_id', 'r.id', 'a.allocated_on', 'a.reversed_on')
            ->orderBy('r.id')
            ->selectRaw('s.student_id, a.allocated_on, a.reversed_on, MAX(r.number) as number, SUM(a.amount) as amount')
            ->get();

        $entries = [];
        foreach ($rows as $row) {
            $entries[] = $this->entry($row, $row->allocated_on, 'refund', $row->number, 'Prepayment refunded', $row->amount, true);
            if ($row->reversed_on !== null) {
                $entries[] = $this->entry($row, $row->reversed_on, 'refund', $row->number, 'Refund cancelled', $row->amount, false);
            }
        }

        return $entries;
    }

    /**
     * A deposit paid back is two entries that cancel out: the charge is given up
     * and the money goes. One used for fees is already there as its transfer payment.
     */
    private function depositRefunds(array $studentIds, string $to): array
    {
        return DB::table('fee_refunds as r')
            ->leftJoin('fee_categories as c', fn ($j) => $j->on('c.id', '=', 'r.fee_category_id')->where('c.school_id', $this->schoolId))
            ->where('r.school_id', $this->schoolId)->whereIn('r.student_id', $studentIds)
            ->where('r.source', RefundSource::Deposit->value)->where('r.destination', RefundDestination::PaidOut->value)
            ->where('r.status', ApprovalStatus::Approved->value)->where('r.refunded_on', '<=', $to)
            ->orderBy('r.id')
            ->get(['r.student_id', 'r.number', 'r.amount', 'r.refunded_on', 'c.name as category'])
            ->flatMap(fn (object $r) => [
                $this->entry($r, $r->refunded_on, 'deposit_release', $r->number, ($r->category ?? 'Deposit').' due back', $r->amount, false),
                $this->entry($r, $r->refunded_on, 'refund', $r->number, ($r->category ?? 'Deposit').' refunded', $r->amount, true),
            ])->all();
    }

    /** @return array{student_id: int, date: string, type: string, reference: ?string, description: string, debit: int, credit: int} */
    private function entry(object $row, string $date, string $type, ?string $reference, string $description, string $amount, bool $isDebit): array
    {
        $cents = Money::cents($amount);

        return [
            'student_id' => (int) $row->student_id, 'date' => substr($date, 0, 10), 'type' => $type, 'reference' => $reference, 'description' => $description,
            'debit' => $isDebit ? $cents : 0, 'credit' => $isDebit ? 0 : $cents,
        ];
    }
}
