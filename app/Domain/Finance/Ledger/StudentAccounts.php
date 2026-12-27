<?php

declare(strict_types=1);

namespace App\Domain\Finance\Ledger;

use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Enums\RefundSource;
use App\Domain\Finance\Models\FeeRefund;

/** Pupils' accounts at a glance, now. For past dates and whole-school totals use the repositories. */
class StudentAccounts
{
    public function __construct(
        private readonly LineBalances $balances,
        private readonly LedgerAllocator $allocator,
    ) {}

    /**
     * Amounts in cents. balance = outstanding - prepaid: negative when the
     * school holds money for the pupil.
     *
     * @return array{billed: int, credited: int, aid: int, sponsored: int, paid: int, outstanding: int, overdue: int, prepaid: int, balance: int, deposits_held: int}
     */
    public function summary(int $studentId): array
    {
        $lines = $this->balances->forStudents([$studentId]);
        $today = SchoolDate::today();
        $outstanding = (int) $lines->sum(fn (LineBalance $b) => $b->outstanding());
        $prepaid = $this->allocator->prepaid($studentId);

        return [
            'billed' => (int) $lines->sum('charged'),
            'credited' => (int) $lines->sum('credited'),
            'aid' => (int) $lines->sum('aid'),
            'sponsored' => (int) $lines->sum('sponsored'),
            'paid' => (int) $lines->sum('paid'),
            'outstanding' => $outstanding,
            'overdue' => (int) $lines->filter(fn (LineBalance $b) => $b->line->due_on !== null && $b->line->due_on->toDateString() < $today)->sum(fn (LineBalance $b) => $b->outstanding()),
            'prepaid' => $prepaid,
            'balance' => $outstanding - $prepaid,
            'deposits_held' => array_sum($this->depositsHeld($studentId)),
        ];
    }

    /** Deposits paid and not yet given back or used. @return array<int, int> fee_category_id => cents */
    public function depositsHeld(int $studentId): array
    {
        $held = [];

        foreach ($this->balances->forStudents([$studentId]) as $balance) {
            if ($balance->isDeposit()) {
                $id = (int) $balance->line->fee_category_id;
                $held[$id] = ($held[$id] ?? 0) + $balance->paid;
            }
        }

        $refunds = FeeRefund::query()->where('student_id', $studentId)
            ->where('source', RefundSource::Deposit)->where('status', ApprovalStatus::Approved)->get();

        foreach ($refunds as $refund) {
            $held[$refund->fee_category_id] = ($held[$refund->fee_category_id] ?? 0) - Money::cents($refund->amount);
        }

        return $held;
    }
}
