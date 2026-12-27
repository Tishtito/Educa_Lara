<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Income is earned; a refundable deposit is held for the family and never counted as revenue. */
enum FeeKind: string
{
    case Income = 'income';
    case RefundableDeposit = 'refundable_deposit';
}
