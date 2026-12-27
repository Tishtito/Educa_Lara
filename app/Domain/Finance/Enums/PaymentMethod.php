<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** How money arrived. Opening and DepositTransfer are not money received. */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Bank = 'bank';
    case Cheque = 'cheque';
    case Mpesa = 'mpesa';
    case Other = 'other';
    case Opening = 'opening';
    case DepositTransfer = 'deposit_transfer';

    /** The methods a person may choose. @return list<self> */
    public static function recordable(): array
    {
        return [self::Cash, self::Bank, self::Cheque, self::Mpesa, self::Other];
    }

    /** Whether it counts as money collected. */
    public function isReceipt(): bool
    {
        return in_array($this, self::recordable(), true);
    }
}
