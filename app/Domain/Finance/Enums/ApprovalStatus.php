<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Used by approval requests and refunds. */
enum ApprovalStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
