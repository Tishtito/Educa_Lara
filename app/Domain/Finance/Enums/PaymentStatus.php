<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** A payment is never edited or deleted, only reversed. */
enum PaymentStatus: string
{
    case Recorded = 'recorded';
    case Reversed = 'reversed';
}
