<?php

declare(strict_types=1);

namespace Libok\Migrations;

/**
 * Roles defined by each organization. Existing memberships keep their built-in role.
 */
final class Version20270103120000 extends AbstractLibokMigration
{
    /** What every member can do in the version before this one. */
    private const MEMBER_PERMISSIONS = ['files.upload', 'items.read', 'items.create', 'items.update', 'items.delete'];

    public function getDescription(): string
    {
        return 'Custom roles per organization.';
    }

    public function up(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        if ($this->isPostgreSQL()) {
            $this->assertApplicationRoleIsSafe();
        }
        $datetime = $this->isSqlite() ? 'DATETIME' : 'TIMESTAMP(0) WITH TIME ZONE';
        $json = $this->isSqlite() ? 'CLOB' : 'JSON';
        $this->addSql("CREATE TABLE organization_roles (id VARCHAR(36) NOT NULL, organization_id VARCHAR(36) NOT NULL, name VARCHAR(80) NOT NULL, level VARCHAR(20) NOT NULL, permissions {$json} NOT NULL, created_at {$datetime} NOT NULL, updated_at {$datetime} NOT NULL, PRIMARY KEY(id), CONSTRAINT chk_organization_roles_level CHECK (level IN ('admin', 'manager', 'member')), CONSTRAINT fk_organization_roles_organization FOREIGN KEY (organization_id) REFERENCES organizations (id) ON DELETE RESTRICT)");
        $this->addSql('CREATE UNIQUE INDEX uniq_organization_roles_name ON organization_roles (organization_id, name)');
        $this->addSql('CREATE UNIQUE INDEX uniq_organization_roles_id ON organization_roles (organization_id, id)');

        $this->addSql('ALTER TABLE organization_memberships ADD role_id VARCHAR(36) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_membership_role ON organization_memberships (organization_id, role_id)');
        if (!$this->isSqlite()) {
            // SQLite cannot add a foreign key to an existing table.
            $this->addSql('ALTER TABLE organization_memberships ADD CONSTRAINT fk_organization_memberships_role_id FOREIGN KEY (organization_id, role_id) REFERENCES organization_roles (organization_id, id) ON DELETE RESTRICT');
        }

        if ($this->isPostgreSQL()) {
            $this->addSql("COMMENT ON COLUMN organization_roles.created_at IS '(DC2Type:datetimetz_immutable)'");
            $this->addSql("COMMENT ON COLUMN organization_roles.updated_at IS '(DC2Type:datetimetz_immutable)'");
        }
        if ($this->isPostgreSQL()) {
            $this->addSql("ALTER TABLE organization_roles ADD CONSTRAINT chk_organization_roles_permissions CHECK (json_typeof(permissions) = 'array')");
        }
        $this->protectTenantTable('organization_roles');
    }

    public function down(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        // Forced policies hide the rows from the migration role too.
        if ($this->isPostgreSQL()) {
            $this->addSql('ALTER TABLE organization_memberships NO FORCE ROW LEVEL SECURITY');
            $this->addSql('ALTER TABLE organization_roles NO FORCE ROW LEVEL SECURITY');
        }
        // Without its custom role a membership would get the permissions of its level, which
        // may be more. Give the lowest role instead, and suspend whoever had less than that.
        $text = $this->isMySQL() ? 'CHAR' : 'TEXT';
        $lacksOne = implode(' OR ', array_map(
            static fn (string $permission): string => "CAST(permissions AS {$text}) NOT LIKE '%\"{$permission}\"%'",
            self::MEMBER_PERMISSIONS,
        ));
        $this->addSql("UPDATE organization_memberships SET status = 'suspended' WHERE status = 'active' AND role_id IN (SELECT id FROM organization_roles WHERE {$lacksOne})");
        $this->addSql("UPDATE organization_memberships SET role = 'member' WHERE role_id IS NOT NULL");
        if ($this->isPostgreSQL()) {
            $this->addSql('ALTER TABLE organization_memberships FORCE ROW LEVEL SECURITY');
        }
        if (!$this->isSqlite()) {
            $this->addSql('ALTER TABLE organization_memberships DROP ' . ($this->isMySQL() ? 'FOREIGN KEY' : 'CONSTRAINT') . ' fk_organization_memberships_role_id');
        }
        $this->addSql('DROP INDEX idx_membership_role' . ($this->isMySQL() ? ' ON organization_memberships' : ''));
        $this->addSql('ALTER TABLE organization_memberships DROP COLUMN role_id');
        $this->addSql('DROP TABLE organization_roles');
    }
}
