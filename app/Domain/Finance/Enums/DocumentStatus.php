<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Only issued documents count. Only notes are ever pending. */
enum DocumentStatus: string
{
    case Pending = 'pending';
    case Issued = 'issued';
    case Rejected = 'rejected';
}
