<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Who bears an award: the school gives the money up, or a sponsor owes it. */
enum Funding: string
{
    case School = 'school';
    case Sponsor = 'sponsor';
}
