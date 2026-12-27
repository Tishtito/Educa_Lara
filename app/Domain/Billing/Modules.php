<?php

declare(strict_types=1);

namespace App\Domain\Billing;

/** The add-ons Elimu Pass sells on top of the base subscription. */
final class Modules
{
    public const FINANCE = 'finance';

    /** @var array<string, string> slug => name */
    public const NAMES = [self::FINANCE => 'Finance'];

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_keys(self::NAMES);
    }
}
