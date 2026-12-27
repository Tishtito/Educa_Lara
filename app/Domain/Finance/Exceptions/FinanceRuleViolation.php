<?php

declare(strict_types=1);

namespace App\Domain\Finance\Exceptions;

use DomainException;

/**
 * A finance action that is well-formed but not allowed now: editing an approved
 * structure, reversing a payment twice, refunding more than is held. Rendered as
 * 409 with the reason (bootstrap/app.php); the message is written for the
 * bursar and says what to do instead.
 */
class FinanceRuleViolation extends DomainException
{
    public function status(): int
    {
        return 409;
    }
}
