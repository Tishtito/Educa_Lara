<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Only approved awards are applied to invoices. */
enum AwardStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Ended = 'ended';
}
