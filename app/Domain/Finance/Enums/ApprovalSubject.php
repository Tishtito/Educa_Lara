<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** What can wait for approval. */
enum ApprovalSubject: string
{
    case Structure = 'structure';
    case Award = 'award';
    case Note = 'note';
    case Refund = 'refund';
    case Reversal = 'reversal';
}
