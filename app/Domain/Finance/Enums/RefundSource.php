<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Which money is given back. */
enum RefundSource: string
{
    case Prepayment = 'prepayment';
    case Deposit = 'deposit';
    case Unidentified = 'unidentified';
    case Sponsor = 'sponsor';
}
