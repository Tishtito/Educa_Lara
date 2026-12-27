<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Queued work: invoice runs and print batches. */
enum RunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
}
