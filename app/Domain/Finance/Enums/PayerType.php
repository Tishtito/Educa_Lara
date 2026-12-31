<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Who handed the money over. */
enum PayerType: string
{
    case Guardian = 'guardian';
    case Sponsor = 'sponsor';
    case Other = 'other';
}
