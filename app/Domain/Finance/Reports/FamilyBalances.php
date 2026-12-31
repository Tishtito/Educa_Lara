<?php

declare(strict_types=1);

namespace App\Domain\Finance\Reports;

use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Repositories\ArrearsRepository;
use App\Domain\Tenancy\TenantManager;

/** What each family owes today: outstanding less prepaid, over the pupils billed to one guardian. In cents. */
class FamilyBalances
{
    public function __construct(private readonly TenantManager $tenancy) {}

    /**
     * Families with something outstanding or prepaid, by guardian name.
     *
     * @param  list<int>|null  $guardianIds  null: every guardian
     * @param  string|null  $upcomingTo  look for unpaid due dates up to this day (upcoming_due)
     * @return array<int, array{guardian: Guardian, students: list<array{id: int, full_name: string, assessment_no: ?string, class_id: ?int, class_name: ?string, balance: int, overdue: int}>, balance: int, overdue: int, oldest_due: ?string, upcoming_due: ?string}> keyed by guardian id
     */
    public function families(?array $guardianIds = null, ?string $upcomingTo = null): array
    {
        $repository = $this->repository();
        $pupils = $guardianIds === null ? null : $repository->pupils(guardianIds: $guardianIds);
        $accounts = $repository->accounts(SchoolDate::today(), $pupils?->keys()->all(), $upcomingTo);
        $families = [];

        foreach ($pupils ?? $repository->pupils() as $id => $pupil) {
            if ($pupil->guardian_id === null || ! isset($accounts[$id])) {
                continue;
            }

            $account = $accounts[$id];
            $family = $families[$pupil->guardian_id] ?? ['students' => [], 'balance' => 0, 'overdue' => 0, 'oldest_due' => null, 'upcoming_due' => null];
            $balance = $account['outstanding'] - $account['prepaid'];

            $family['students'][] = [
                'id' => (int) $id, 'full_name' => $pupil->full_name, 'assessment_no' => $pupil->assessment_no,
                'class_id' => $pupil->class_id === null ? null : (int) $pupil->class_id, 'class_name' => $pupil->class_name,
                'balance' => $balance, 'overdue' => $account['overdue'],
            ];
            $family['balance'] += $balance;
            $family['overdue'] += $account['overdue'];
            $family['oldest_due'] = min(array_filter([$family['oldest_due'], $account['oldest_due']]) ?: [null]);
            $family['upcoming_due'] = max($family['upcoming_due'], $account['upcoming_due']);
            $families[$pupil->guardian_id] = $family;
        }

        return Guardian::query()->whereIn('id', array_keys($families))->orderBy('name')->orderBy('id')->get()
            ->mapWithKeys(fn (Guardian $g) => [$g->id => ['guardian' => $g] + $families[$g->id]])->all();
    }

    /**
     * What each pupil owes, never below zero, to pre-fill report cards.
     *
     * @param  list<int>  $studentIds
     * @return array<int, int> student id => cents
     */
    public function owedBy(array $studentIds): array
    {
        $accounts = $this->repository()->accounts(SchoolDate::today(), $studentIds);

        return array_map(fn (array $a) => max(0, $a['outstanding'] - $a['prepaid']), $accounts) + array_fill_keys($studentIds, 0);
    }

    private function repository(): ArrearsRepository
    {
        return new ArrearsRepository($this->tenancy->currentOrFail()->id);
    }
}
