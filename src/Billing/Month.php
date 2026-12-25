<?php

declare(strict_types=1);

namespace App\Billing;

/** Months are in UTC, and are written like 2027-01. */
final class Month
{
    /** @return \DateTimeImmutable|null its first day, or null if the text is not a month */
    public static function parse(string $month): ?\DateTimeImmutable
    {
        return 1 === preg_match('~^20\d\d-(0[1-9]|1[0-2])\z~', $month)
            ? new \DateTimeImmutable($month.'-01', new \DateTimeZone('UTC'))
            : null;
    }

    public static function current(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('first day of this month midnight', new \DateTimeZone('UTC'));
    }
}
