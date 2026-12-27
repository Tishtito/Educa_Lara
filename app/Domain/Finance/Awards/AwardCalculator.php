<?php

declare(strict_types=1);

namespace App\Domain\Finance\Awards;

use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeCategory;

/**
 * Shares awards over charges. Pure arithmetic, so an invoice preview and the
 * issued invoice give the same aid.
 */
final class AwardCalculator
{
    /**
     * Awards are taken in the order given. Each takes at most what the ones
     * before it left, so several together never take a charge below zero.
     *
     * @param  iterable<FeeAward>  $awards  with categories loaded
     * @param  array<int|string, array{category: ?FeeCategory, net: int, left: int}>  $lines  in ledger order. net: the
     *                                                                                        charge less credit notes; left: what no award covers yet
     * @param  array<int, int>  $fixedUsed  award id => cents of a fixed award already used this term
     * @param  array<string, true>  $done  "award:line" pairs a percentage was already taken of
     * @return list<array{award: FeeAward, line: int|string, cents: int}>
     */
    public static function share(iterable $awards, array $lines, array $fixedUsed = [], array $done = []): array
    {
        $shares = [];

        foreach ($awards as $award) {
            $only = $award->categories->modelKeys();
            $fixed = $award->value_type === 'fixed';
            $budget = $fixed ? Money::cents($award->value) - ($fixedUsed[$award->id] ?? 0) : 0;

            foreach ($lines as $key => $line) {
                // A deposit is given back, so there is nothing to waive; a balance
                // brought forward has no fee type and predates the award.
                if ($line['category']?->kind !== FeeKind::Income || ($only !== [] && ! in_array($line['category']->id, $only, true))) {
                    continue;
                }

                $wanted = $fixed ? $budget : (isset($done["{$award->id}:{$key}"]) ? 0 : Money::percent($line['net'], $award->value));
                $cents = min($wanted, $lines[$key]['left']);

                if ($cents > 0) {
                    $shares[] = ['award' => $award, 'line' => $key, 'cents' => $cents];
                    $lines[$key]['left'] -= $cents;
                    $budget -= $fixed ? $cents : 0;
                }
            }
        }

        return $shares;
    }
}
