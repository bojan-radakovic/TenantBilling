<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Support\Database;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SchemaTest extends KernelTestCase
{
    /** So a new table cannot be forgotten. */
    public function testEveryTableWithTenantIdHasThePolicy(): void
    {
        $tables = Database::owner()->fetchAllAssociative(<<<'SQL'
            SELECT c.relname AS name, c.relrowsecurity AS enabled, p.polcmd AS command, p.polpermissive AS permissive,
                   pg_get_expr(p.polqual, p.polrelid) AS visible, pg_get_expr(p.polwithcheck, p.polrelid) AS writable
            FROM pg_class c
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' AND NOT a.attisdropped
            LEFT JOIN pg_policy p ON p.polrelid = c.oid
            WHERE c.relkind IN ('r', 'p') AND c.relnamespace = 'public'::regnamespace
            SQL);

        self::assertNotEmpty($tables);
        $condition = "(tenant_id = (current_setting('app.tenant_id'::text))::bigint)";
        foreach ($tables as $table) {
            self::assertSame(
                ['enabled' => true, 'command' => '*', 'permissive' => true, 'visible' => $condition, 'writable' => $condition],
                array_diff_key($table, ['name' => true]),
                \sprintf('table %s', \is_string($table['name']) ? $table['name'] : '?'),
            );
        }
    }

    public function testServiceUsesRoleThatThePoliciesBind(): void
    {
        $role = self::getContainer()->get(Connection::class)->fetchAssociative(<<<'SQL'
            SELECT rolname, rolsuper, rolbypassrls,
                   (SELECT count(*) FROM pg_class WHERE pg_has_role(current_user, relowner, 'MEMBER')) AS owned
            FROM pg_roles WHERE rolname = current_user
            SQL);

        self::assertSame(['rolname' => 'billing_app', 'rolsuper' => false, 'rolbypassrls' => false, 'owned' => 0], $role);
    }
}
