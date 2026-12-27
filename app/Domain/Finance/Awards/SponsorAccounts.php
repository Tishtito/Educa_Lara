<?php

declare(strict_types=1);

namespace App\Domain\Finance\Awards;

use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeAllocation;
use App\Domain\Finance\Models\FeeAwardApplication;
use App\Domain\Finance\Models\FeePaymentSplit;
use Illuminate\Support\Collection;

/** What sponsors owe: the amounts moved to them, less what they have paid towards those amounts. */
class SponsorAccounts
{
    /**
     * @param  list<int>  $sponsorIds
     *                                 held is money they paid that is on no award yet.
     * @return array<int, array{owed: int, paid: int, balance: int, held: int}> cents, keyed by sponsor id
     */
    public function balances(array $sponsorIds): array
    {
        $accounts = array_fill_keys($sponsorIds, ['owed' => 0, 'paid' => 0, 'balance' => 0, 'held' => 0]);
        $applications = $this->active()->whereIn('fee_sponsor_id', $sponsorIds)->get(['id', 'fee_sponsor_id', 'amount']);
        $paid = $this->paid($applications->modelKeys());

        foreach ($applications as $application) {
            $account = &$accounts[$application->fee_sponsor_id];
            $account['owed'] += Money::cents($application->amount);
            $account['paid'] += $paid[$application->id] ?? 0;
            $account['balance'] = $account['owed'] - $account['paid'];
            unset($account);
        }

        $splits = FeePaymentSplit::query()->whereIn('fee_sponsor_id', $sponsorIds)->whereNull('reversed_on')
            ->withSum(['allocations as used' => fn ($q) => $q->whereNull('reversed_on')], 'amount')->get();
        foreach ($splits as $split) {
            $accounts[$split->fee_sponsor_id]['held'] += Money::cents($split->amount) - Money::cents((string) $split->getAttribute('used'));
        }

        return $accounts;
    }

    /** @return Collection<int, FeeAwardApplication> */
    public function applications(int $sponsorId): Collection
    {
        return $this->active()->where('fee_sponsor_id', $sponsorId)->with(['line.document', 'award.scheme'])->orderByDesc('applied_on')->orderByDesc('id')->get();
    }

    /** @param  list<int>  $applicationIds  @return array<int, int> application id => cents */
    public function paid(array $applicationIds): array
    {
        $paid = [];

        foreach (array_chunk($applicationIds, 1000) as $ids) {
            $paid += FeeAllocation::query()->whereIn('fee_award_application_id', $ids)->whereNull('reversed_on')
                ->groupBy('fee_award_application_id')->selectRaw('fee_award_application_id, SUM(amount) as total')
                ->pluck('total', 'fee_award_application_id')->map(fn ($t) => Money::cents((string) $t))->all();
        }

        return $paid;
    }

    private function active()
    {
        return FeeAwardApplication::query()->whereNull('reversed_on');
    }
}
