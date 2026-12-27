<?php

declare(strict_types=1);

namespace App\Domain\Finance\Reports;

use App\Domain\Finance\Enums\ApprovalStatus;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\FeeApproval;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Repositories\ArrearsRepository;
use App\Domain\Finance\Repositories\RevenueRepository;
use App\Domain\Tenancy\TenantManager;

/** The overview, arrears and revenue screens, for the current school. */
class FeeReports
{
    private const AGE_LABELS = [
        'not_due' => 'Not due yet', 'd0_30' => 'Up to 30 days', 'd31_60' => '31 to 60 days',
        'd61_90' => '61 to 90 days', 'd91_180' => '91 to 180 days', 'd180_plus' => 'More than 180 days',
    ];

    public function __construct(private readonly TenantManager $tenancy) {}

    /**
     * @param  array{academic_year_id?: ?int, term_id?: ?int, class_id?: ?int, fee_category_id?: ?int}  $filters
     * @return array<string, mixed>
     */
    public function arrears(string $groupBy, string $asOf, array $filters): array
    {
        $repository = $this->arrearsRepository();
        $rows = $repository->grouped($groupBy, $asOf, $filters);

        if ($groupBy === 'age') {
            // Always all six, in order of age.
            $found = $rows->keyBy('group_key');
            $rows = collect(ArrearsRepository::BUCKETS)->map(fn (string $bucket) => $found->get($bucket)
                ?? (object) (['group_key' => $bucket, 'detail' => null, 'students' => 0, 'overdue' => '0', 'outstanding' => '0'] + array_fill_keys(ArrearsRepository::BUCKETS, '0')));
        }

        $prepaid = match ($groupBy) {
            'student' => $repository->prepaid($asOf),
            'guardian' => $this->prepaidByGuardian($repository, $asOf),
            default => null,
        };

        return [
            'as_of' => $asOf,
            'group_by' => $groupBy,
            'rows' => $rows->map(fn (object $row) => [
                'key' => $groupBy === 'age' || $row->group_key === null ? $row->group_key : (int) $row->group_key,
                'label' => $groupBy === 'age' ? self::AGE_LABELS[$row->group_key] : ($row->label ?? match ($groupBy) {
                    'guardian' => 'No guardian recorded',
                    'class', 'grade' => 'Not in a class this year',
                    'stream' => 'No stream',
                    default => 'Brought forward',
                }),
                'detail' => $row->detail ?: null,
                ...$this->amounts($row),
                ...($prepaid === null ? [] : ['phone' => $row->phone, 'prepaid' => Money::json($prepaid[(int) $row->group_key] ?? 0)]),
            ])->values()->all(),
            'totals' => $this->amounts($repository->totals($asOf, $filters)),
        ];
    }

    /** @return array<string, mixed> */
    public function revenue(string $from, string $to): array
    {
        $repository = $this->revenueRepository();
        $billed = $repository->billedInPeriod($from, $to);
        $names = $repository->incomeCategories()->pluck('name', 'id')->all();
        $collected = $repository->collectedByCategory($from, $to);

        $rows = [];
        foreach ($names as $id => $name) {
            [$gross, $credited, $aid, $sponsored] = [$billed['billed'][$id] ?? 0, $billed['credited'][$id] ?? 0, $billed['aid'][$id] ?? 0, $billed['sponsored'][$id] ?? 0];
            if ($gross || $credited || $aid || $sponsored) {
                // Sponsored fees are still earned; only who owes them changed.
                $rows[] = [
                    'id' => $id, 'name' => $name, 'billed' => Money::json($gross), 'credited' => Money::json($credited),
                    'aid' => Money::json($aid), 'sponsored' => Money::json($sponsored), 'net' => Money::json($gross - $credited - $aid),
                ];
            }
        }

        return [
            'from' => $from,
            'to' => $to,
            'billed_by_category' => $rows,
            'collected_by_method' => $this->list($repository->collectedByMethod($from, $to), fn ($method, $cents) => ['method' => $method, 'amount' => Money::json($cents)]),
            'collected_by_category' => array_values(array_filter(array_map(
                fn (int $id, string $name) => isset($collected[$id]) ? ['id' => $id ?: null, 'name' => $name, 'collected' => Money::json($collected[$id])] : null,
                array_keys($names + [0 => '']), array_values($names + [0 => 'Brought forward']),
            ))),
            'liabilities' => array_map(Money::json(...), $repository->liabilities($to)),
            'refunds' => Money::json($repository->refunded($from, $to)),
            'deposits_used_for_fees' => Money::json($repository->depositsUsed($from, $to)),
        ];
    }

    /**
     * Where the chosen year's or term's fees stand today: billed less credits,
     * aid and what sponsors took on, how much of it is in, how much is not.
     * prepaid, unidentified and deposits_held are the whole school's, now: that
     * money does not belong to a term.
     *
     * @return array<string, mixed>
     */
    public function overview(?int $academicYearId, ?int $termId): array
    {
        $today = SchoolDate::today();
        $repository = $this->revenueRepository();
        $standing = $repository->standingFor($today, $academicYearId, $termId);
        $arrears = $this->amounts($this->arrearsRepository()->totals($today, ['academic_year_id' => $academicYearId, 'term_id' => $termId]));
        $names = $repository->incomeCategories()->pluck('name', 'id')->all() + [0 => 'Brought forward'];

        $byCategory = [];
        foreach ($names as $id => $name) {
            if (isset($standing['billed'][$id])) {
                $byCategory[] = ['name' => $name, 'billed' => Money::json($standing['billed'][$id]), 'collected' => Money::json($standing['collected'][$id] ?? 0)];
            }
        }

        [$billed, $credited, $aid, $collected, $otherwise] = array_map(fn (string $k) => array_sum($standing[$k]), ['billed', 'credited', 'aid', 'collected', 'otherwise']);
        $expected = $billed - $credited - $aid;

        return [
            'billed' => Money::json($billed),
            'credited' => Money::json($credited),
            'aid' => Money::json($aid),
            'collected' => Money::json($collected),
            'settled_otherwise' => Money::json($otherwise),
            'outstanding' => $arrears['outstanding'],
            'overdue' => $arrears['overdue'],
            ...array_map(Money::json(...), $repository->liabilities($today)),
            'sponsors_owe' => Money::json($repository->sponsorsOwe($today, $academicYearId, $termId)),
            'collection_rate' => $expected > 0 ? round(($collected + $otherwise) * 100 / $expected, 1) : null,
            'pending_approvals' => FeeApproval::query()->where('status', ApprovalStatus::Pending)->count(),
            'ageing' => array_intersect_key($arrears, array_flip(ArrearsRepository::BUCKETS)),
            'by_category' => $byCategory,
            'recent_payments' => $this->recentPayments(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function recentPayments(): array
    {
        return FeePayment::query()
            ->whereIn('method', PaymentMethod::recordable())
            ->with(['guardian', 'sponsor', 'splits' => fn ($q) => $q->whereNull('reversed_on')->with('student')])
            ->orderByDesc('received_on')->orderByDesc('id')->limit(5)->get()
            ->map(fn (FeePayment $p) => [
                'id' => $p->id,
                'number' => $p->number,
                'payer_name' => $p->payer_name ?? $p->guardian?->name ?? $p->sponsor?->name,
                'method' => $p->method->value,
                'amount' => Money::json(Money::cents($p->amount)),
                'received_on' => $p->received_on->toDateString(),
                'status' => $p->status->value,
                'unidentified' => $p->status === PaymentStatus::Reversed ? 0.0
                    : Money::json(Money::cents($p->amount) - $p->splits->sum(fn (FeePaymentSplit $s) => Money::cents($s->amount))),
                'students' => $p->splits->map(fn (FeePaymentSplit $s) => $s->student?->full_name)->filter()->unique()->values()->all(),
            ])->all();
    }

    /** @return array<int, int> guardian id => cents; 0: pupils with no guardian */
    private function prepaidByGuardian(ArrearsRepository $repository, string $asOf): array
    {
        $prepaid = $repository->prepaid($asOf);
        $sums = [];

        foreach ($prepaid === [] ? [] : $repository->pupils(array_keys($prepaid)) as $id => $pupil) {
            $sums[(int) $pupil->guardian_id] = ($sums[(int) $pupil->guardian_id] ?? 0) + $prepaid[$id];
        }

        return $sums;
    }

    /** @return array<string, int|float> */
    private function amounts(object $row): array
    {
        $amounts = ['students' => (int) $row->students];
        foreach ([...ArrearsRepository::BUCKETS, 'overdue', 'outstanding'] as $column) {
            $amounts[$column] = Money::json(Money::cents((string) $row->{$column}));
        }

        return $amounts;
    }

    private function list(array $sums, callable $row): array
    {
        return array_map($row, array_keys($sums), array_values($sums));
    }

    private function arrearsRepository(): ArrearsRepository
    {
        return new ArrearsRepository($this->tenancy->currentOrFail()->id);
    }

    private function revenueRepository(): RevenueRepository
    {
        return new RevenueRepository($this->tenancy->currentOrFail()->id);
    }
}
