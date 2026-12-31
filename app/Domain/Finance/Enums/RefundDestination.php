<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Paid out, or (deposits only) used for the pupil's fees. */
enum RefundDestination: string
{
    case PaidOut = 'paid_out';
    case Fees = 'fees';
}
