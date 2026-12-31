<?php

declare(strict_types=1);

namespace App\Domain\Finance\Repositories;

use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\RefundDestination;
use App\Domain\Finance\Enums\RefundSource;
use App\Domain\Finance\Ledger\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What was billed and what came in. All results in cents.
 *
 * For a period, a thing done in it adds and a thing undone in it subtracts, on
 * its own day. So reversing a March payment in May lowers May and leaves the
 * March the school has already reported alone.
 *
 * Refundable deposits are left out of every figure except liabilities() and the
 * money received by method.
 */
class RevenueRepository
{
    public function __construct(private readonly int $schoolId) {}

    /**
     * Income fee types in a period, by issue date. Balances brought forward are
     * left out: they were earned before the school used this module.
     *
     * @return array{billed: array<int, int>, credited: array<int, int>, aid: array<int, int>, sponsored: array<int, int>} fee type id => cents
     */
    public function billedInPeriod(string $from, string $to): array
    {
        $types = [DocumentType::Invoice->value, DocumentType::DebitNote->value];
        $sum = fn (string $amount, string $on, ?string $until = null) => $this->during($amount, $on, $until, $from, $to);

        return $this->billing($sum, fn (Builder $q) => $q->whereIn('d.type', $types)->whereNotNull('l.fee_category_id'));
    }

    /**
     * The same for one year's or term's charges, as they stand at the end of
     * $asOf, with what has been collected against them. otherwise: paid with a
     * deposit or a credit brought forward, which is not money received now, but
     * without which paid bills would look unpaid. Key 0: brought forward.
     *
     * @return array{billed: array<int, int>, credited: array<int, int>, aid: array<int, int>, sponsored: array<int, int>, collected: array<int, int>, otherwise: array<int, int>}
     */
    public function standingFor(string $asOf, ?int $academicYearId, ?int $termId): array
    {
        $sum = fn (string $amount, string $on, ?string $until = null) => $this->asAt($amount, $on, $until, $asOf);
        $scope = fn (Builder $q) => $this->scope($q, $academicYearId, $termId);

        return $this->billing($sum, $scope) + [
            'collected' => $this->collected($sum, $scope),
            'otherwise' => $this->collected($sum, $scope, [PaymentMethod::Opening->value, PaymentMethod::DepositTransfer->value]),
        ];
    }

    /** Money received in a period less money reversed in it, whatever it was for. @return array<string, int> method => cents */
    public function collectedByMethod(string $from, string $to): array
    {
        [$sql, $bindings] = $this->during('p.amount', 'p.received_on', 'p.reversed_on', $from, $to);

        return $this->sums(DB::table('fee_payments as p')->where('p.school_id', $this->schoolId)
            ->whereIn('p.method', $this->receiptMethods())
            ->groupBy('p.method')->selectRaw("p.method as k, SUM({$sql}) as total", $bindings));
    }

    /**
     * Money received that was put to each income fee type in a period, sponsors'
     * included. Less than collectedByMethod() by deposits and by what was still
     * prepaid or unidentified. Key 0: brought forward.
     *
     * @return array<int, int> fee type id => cents
     */
    public function collectedByCategory(string $from, string $to): array
    {
        return $this->collected(
            fn (string $amount, string $on, ?string $until = null) => $this->during($amount, $on, $until, $from, $to),
            fn (Builder $q) => $q,
        );
    }

    /**
     * Money the school holds but has not earned, at the end of $asOf.
     * prepaid includes what sponsors have paid ahead.
     *
     * @return array{prepaid: int, unidentified: int, deposits_held: int}
     */
    public function liabilities(string $asOf): array
    {
        $payments = $this->total(DB::table('fee_payments as p')->where('p.school_id', $this->schoolId), $this->asAt('p.amount', 'p.received_on', 'p.reversed_on', $asOf));
        $splits = $this->total(DB::table('fee_payment_splits as s')->where('s.school_id', $this->schoolId), $this->asAt('s.amount', 's.split_on', 's.reversed_on', $asOf));
        $used = $this->total(
            DB::table('fee_allocations as a')->join('fee_payment_splits as s', 's.id', '=', 'a.fee_payment_split_id')
                ->where('a.school_id', $this->schoolId)->where('s.school_id', $this->schoolId)
                ->where('s.split_on', '<=', $asOf)->where(fn (Builder $q) => $q->whereNull('s.reversed_on')->orWhere('s.reversed_on', '>', $asOf)),
            $this->asAt('a.amount', 'a.allocated_on', 'a.reversed_on', $asOf),
        );

        $deposits = $this->total(
            DB::table('fee_allocations as a')
                ->join('fee_document_lines as l', 'l.id', '=', 'a.fee_document_line_id')
                ->join('fee_categories as c', 'c.id', '=', 'l.fee_category_id')
                ->where('a.school_id', $this->schoolId)->where('l.school_id', $this->schoolId)->where('c.school_id', $this->schoolId)
                ->where('c.kind', FeeKind::RefundableDeposit->value),
            $this->asAt('a.amount', 'a.allocated_on', 'a.reversed_on', $asOf),
        );
        $returned = $this->total(
            $this->approvedRefunds()->where('r.source', RefundSource::Deposit->value),
            $this->asAt('r.amount', 'r.refunded_on', null, $asOf),
        );

        return ['prepaid' => $splits - $used, 'unidentified' => $payments - $splits, 'deposits_held' => $deposits - $returned];
    }

    /** Money paid back to people in a period. A deposit used for fees never left the school. */
    public function refunded(string $from, string $to): int
    {
        return $this->total(
            $this->approvedRefunds()->where('r.destination', RefundDestination::PaidOut->value),
            $this->during('r.amount', 'r.refunded_on', null, $from, $to),
        );
    }

    /** Deposits put to fees in a period: no longer owed back, and no new money. */
    public function depositsUsed(string $from, string $to): int
    {
        return $this->total(
            $this->approvedRefunds()->where('r.destination', RefundDestination::Fees->value),
            $this->during('r.amount', 'r.refunded_on', null, $from, $to),
        );
    }

    /** What sponsors have taken on and not yet paid. */
    public function sponsorsOwe(string $asOf, ?int $academicYearId = null, ?int $termId = null): int
    {
        $charges = fn (Builder $q) => $this->scope($q
            ->join('fee_document_lines as l', 'l.id', '=', 'ap.fee_document_line_id')
            ->join('fee_documents as d', 'd.id', '=', 'l.fee_document_id')
            ->where('l.school_id', $this->schoolId)->where('d.school_id', $this->schoolId), $academicYearId, $termId);

        $owed = $this->total(
            $charges(DB::table('fee_award_applications as ap')->where('ap.school_id', $this->schoolId)->whereNotNull('ap.fee_sponsor_id')),
            $this->asAt('ap.amount', 'ap.applied_on', 'ap.reversed_on', $asOf),
        );
        $paid = $this->total(
            $charges(DB::table('fee_allocations as a')->join('fee_award_applications as ap', 'ap.id', '=', 'a.fee_award_application_id')
                ->where('a.school_id', $this->schoolId)->where('ap.school_id', $this->schoolId)),
            $this->asAt('a.amount', 'a.allocated_on', 'a.reversed_on', $asOf),
        );

        return $owed - $paid;
    }

    /** Fee types by id, in the school's order. @return Collection<int, object{id: int, name: string}> */
    public function incomeCategories(): Collection
    {
        return DB::table('fee_categories')->where('school_id', $this->schoolId)->where('kind', FeeKind::Income->value)
            ->orderBy('sort_order')->orderBy('name')->get(['id', 'name']);
    }

    /** @return array{billed: array<int, int>, credited: array<int, int>, aid: array<int, int>, sponsored: array<int, int>} */
    private function billing(callable $sum, callable $only): array
    {
        $by = fn (Builder $q, array $amount) => $this->sums($only($this->incomeLines($q))
            ->groupByRaw('COALESCE(l.fee_category_id, 0)')
            ->selectRaw("COALESCE(l.fee_category_id, 0) as k, SUM({$amount[0]}) as total", $amount[1]));

        $awards = fn () => DB::table('fee_award_applications as ap')
            ->join('fee_document_lines as l', 'l.id', '=', 'ap.fee_document_line_id')
            ->where('ap.school_id', $this->schoolId);

        return [
            'billed' => $by(DB::table('fee_document_lines as l'), $sum('l.amount', 'd.issued_on')),
            // Under the fee type of the charge it reduces.
            'credited' => $by(DB::table('fee_document_lines as cl')
                ->join('fee_documents as cd', 'cd.id', '=', 'cl.fee_document_id')
                ->join('fee_document_lines as l', 'l.id', '=', 'cl.against_line_id')
                ->where('cl.school_id', $this->schoolId)->where('cd.school_id', $this->schoolId)
                ->where('cd.type', DocumentType::CreditNote->value)->where('cd.status', DocumentStatus::Issued->value), $sum('cl.amount', 'cd.issued_on')),
            'aid' => $by($awards()->whereNull('ap.fee_sponsor_id'), $sum('ap.amount', 'ap.applied_on', 'ap.reversed_on')),
            'sponsored' => $by($awards()->whereNotNull('ap.fee_sponsor_id'), $sum('ap.amount', 'ap.applied_on', 'ap.reversed_on')),
        ];
    }

    /** @return array<int, int> */
    private function collected(callable $sum, callable $only, ?array $methods = null): array
    {
        [$sql, $bindings] = $sum('a.amount', 'a.allocated_on', 'a.reversed_on');

        // A family pays the charge itself, a sponsor the award on it.
        $query = DB::table('fee_allocations as a')
            ->join('fee_payment_splits as s', 's.id', '=', 'a.fee_payment_split_id')
            ->join('fee_payments as p', 'p.id', '=', 's.fee_payment_id')
            ->leftJoin('fee_award_applications as ap', fn (JoinClause $j) => $j->on('ap.id', '=', 'a.fee_award_application_id')->where('ap.school_id', $this->schoolId))
            ->join('fee_document_lines as l', fn (JoinClause $j) => $j->whereRaw('l.id = COALESCE(a.fee_document_line_id, ap.fee_document_line_id)'))
            ->where('a.school_id', $this->schoolId)->where('s.school_id', $this->schoolId)->where('p.school_id', $this->schoolId)
            ->whereIn('p.method', $methods ?? $this->receiptMethods());

        return $this->sums($only($this->incomeLines($query))
            ->groupByRaw('COALESCE(l.fee_category_id, 0)')
            ->selectRaw("COALESCE(l.fee_category_id, 0) as k, SUM({$sql}) as total", $bindings));
    }

    /** Keeps issued charges (l) that are not deposits, and adds their document as d. */
    private function incomeLines(Builder $query): Builder
    {
        return $query
            ->join('fee_documents as d', 'd.id', '=', 'l.fee_document_id')
            ->leftJoin('fee_categories as c', fn (JoinClause $j) => $j->on('c.id', '=', 'l.fee_category_id')->where('c.school_id', $this->schoolId))
            ->where('l.school_id', $this->schoolId)->where('d.school_id', $this->schoolId)
            ->where('d.status', DocumentStatus::Issued->value)->whereIn('d.type', DocumentType::charges())
            ->where(fn (Builder $q) => $q->whereNull('l.fee_category_id')->orWhere('c.kind', FeeKind::Income->value));
    }

    private function scope(Builder $query, ?int $academicYearId, ?int $termId): Builder
    {
        return $query
            ->when($academicYearId, fn (Builder $q) => $q->where('d.academic_year_id', $academicYearId))
            ->when($termId, fn (Builder $q) => $q->where('d.term_id', $termId));
    }

    private function approvedRefunds(): Builder
    {
        return DB::table('fee_refunds as r')->where('r.school_id', $this->schoolId)->where('r.status', ApprovalStatus::Approved->value);
    }

    /** @return array{0: string, 1: list<string>} the amount if it stood at the end of $asOf */
    private function asAt(string $amount, string $on, ?string $until, string $asOf): array
    {
        return $until === null
            ? ["CASE WHEN {$on} <= ? THEN {$amount} ELSE 0 END", [$asOf]]
            : ["CASE WHEN {$on} <= ? AND ({$until} IS NULL OR {$until} > ?) THEN {$amount} ELSE 0 END", [$asOf, $asOf]];
    }

    /** @return array{0: string, 1: list<string>} the amount if done in the period, less it if undone in the period */
    private function during(string $amount, string $on, ?string $until, string $from, string $to): array
    {
        $done = "CASE WHEN {$on} BETWEEN ? AND ? THEN {$amount} ELSE 0 END";

        return $until === null
            ? [$done, [$from, $to]]
            : ["{$done} - CASE WHEN {$until} BETWEEN ? AND ? THEN {$amount} ELSE 0 END", [$from, $to, $from, $to]];
    }

    /** @param  array{0: string, 1: list<string>}  $amount */
    private function total(Builder $query, array $amount): int
    {
        return Money::cents((string) $query->selectRaw("COALESCE(SUM({$amount[0]}), 0) as total", $amount[1])->value('total'));
    }

    /** @return array<int|string, int> without zeros */
    private function sums(Builder $query): array
    {
        return $query->pluck('total', 'k')->map(fn ($total) => Money::cents((string) $total))->filter()->all();
    }

    /** @return list<string> */
    private function receiptMethods(): array
    {
        return array_map(fn (PaymentMethod $m) => $m->value, PaymentMethod::recordable());
    }
}
