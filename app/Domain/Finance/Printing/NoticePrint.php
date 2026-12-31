<?php

declare(strict_types=1);

namespace App\Domain\Finance\Printing;

use App\Domain\Finance\Ledger\SchoolDate;
use App\Domain\Finance\Reports\FamilyBalances;
use App\Domain\Finance\Reports\FinanceSettings;

/** Balance notices on paper, one page a family, for guardians without an email. */
class NoticePrint implements PrintSource
{
    public function __construct(
        private readonly FamilyBalances $balances,
        private readonly FinanceSettings $settings,
        private readonly FeePrinter $printer,
    ) {}

    /** @param  array{guardian_ids: list<int>}  $params */
    public function render(array $params): array
    {
        $instructions = $this->settings->get()['payment_instructions'];
        $pages = [];

        foreach ($this->balances->families(array_map(intval(...), $params['guardian_ids'])) as $family) {
            if ($family['balance'] > 0) {
                $pages[] = ['title' => 'Fee balance notice', 'as_of' => SchoolDate::today(), 'payment_instructions' => $instructions] + $family;
            }
        }

        return $pages === [] ? ['pdf' => '', 'count' => 0] : ['pdf' => $this->printer->pdf('notice', $pages), 'count' => count($pages)];
    }
}
