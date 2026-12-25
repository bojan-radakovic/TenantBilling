<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Contract: only after no running code uses tenants.api_key_hash any more. */
final class Version20270101000005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'API keys only in their own table (contract)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('DROP TRIGGER copy_api_key ON tenants');
        $this->addSql('DROP FUNCTION copy_api_key()');
        $this->addSql('ALTER TABLE tenants DROP COLUMN api_key_hash');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql("ALTER TABLE tenants ADD COLUMN api_key_hash text UNIQUE CHECK (api_key_hash ~ '^[0-9a-f]{64}$')");
        // The old column has room for one key, so the newest one that still works stays.
        $this->addSql(<<<'SQL'
            UPDATE tenants SET api_key_hash = (
                SELECT key_hash FROM api_keys WHERE tenant_id = tenants.id ORDER BY revoked_at DESC NULLS FIRST, id DESC LIMIT 1
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE FUNCTION copy_api_key() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO public.api_keys (tenant_id, key_hash, created_at) VALUES (NEW.id, NEW.api_key_hash, NEW.created_at);
                RETURN NULL;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER copy_api_key AFTER INSERT ON tenants
                FOR EACH ROW WHEN (NEW.api_key_hash IS NOT NULL) EXECUTE FUNCTION copy_api_key()
            SQL);
    }
}
