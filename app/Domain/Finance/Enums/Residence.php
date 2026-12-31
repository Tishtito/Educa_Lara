<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Whether a pupil boards. */
enum Residence: string
{
    case Day = 'day';
    case Boarding = 'boarding';
}
