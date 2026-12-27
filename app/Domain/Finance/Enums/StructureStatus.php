<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** draft -> submitted -> approved -> superseded. Rejection returns it to draft; approved is frozen. */
enum StructureStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Superseded = 'superseded';
}
