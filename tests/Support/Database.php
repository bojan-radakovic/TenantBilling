<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;

/** Connects as the owner, which the policies do not bind, to clean up and to see everything. */
final class Database
{
    private static ?Connection $owner = null;

    public static function owner(): Connection
    {
        $url = $_SERVER['OWNER_DATABASE_URL'] ?? null;
        \assert(\is_string($url), 'OWNER_DATABASE_URL is not set');

        return self::$owner ??= DriverManager::getConnection(
            new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url),
        );
    }

    public static function clean(): void
    {
        self::owner()->executeStatement('TRUNCATE tenants, api_keys, price_plans, price_audit, usage_events, event_conflicts, failed_messages, invoices, invoice_lines RESTART IDENTITY');
    }
}
