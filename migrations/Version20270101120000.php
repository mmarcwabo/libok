<?php

declare(strict_types=1);

namespace Libok\Migrations;

/**
 * PostgreSQL only: the other engines already match the mapping. Each TYPE JSON rewrites
 * its table under an exclusive lock. No timestamp is converted.
 */
final class Version20270101120000 extends AbstractLibokMigration
{
    private const DATETIME_COLUMNS = [
        'users' => ['created_at'],
        'refresh_tokens' => ['expires_at', 'revoked_at', 'created_at'],
        'audit_logs' => ['created_at'],
        'organizations' => ['created_at', 'updated_at'],
        'organization_memberships' => ['created_at', 'updated_at'],
        'items' => ['created_at'],
        'outbox_events' => ['available_at', 'created_at', 'published_at'],
        'idempotency_keys' => ['created_at', 'expires_at'],
    ];

    public function getDescription(): string
    {
        return 'Align the PostgreSQL schema with the Doctrine mapping (JSON columns, type comments).';
    }

    public function up(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        if (!$this->isPostgreSQL()) {
            return;
        }

        $this->addSql('ALTER TABLE users ALTER roles DROP DEFAULT');
        $this->addSql('ALTER TABLE users ALTER roles TYPE JSON USING roles::json');
        $this->addSql('ALTER TABLE audit_logs ALTER payload TYPE JSON USING payload::json');
        $this->addSql('ALTER TABLE outbox_events ALTER payload TYPE JSON USING payload::json');
        foreach (self::DATETIME_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $this->addSql("COMMENT ON COLUMN {$table}.{$column} IS '(DC2Type:datetimetz_immutable)'");
            }
        }
    }

    public function down(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        if (!$this->isPostgreSQL()) {
            return;
        }

        foreach (self::DATETIME_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $this->addSql("COMMENT ON COLUMN {$table}.{$column} IS NULL");
            }
        }
        $this->addSql('ALTER TABLE outbox_events ALTER payload TYPE TEXT USING payload::text');
        $this->addSql('ALTER TABLE audit_logs ALTER payload TYPE TEXT USING payload::text');
        $this->addSql('ALTER TABLE users ALTER roles TYPE TEXT USING roles::text');
        $this->addSql('ALTER TABLE users ALTER roles SET DEFAULT \'["member"]\'');
    }
}
