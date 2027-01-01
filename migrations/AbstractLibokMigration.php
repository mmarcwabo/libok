<?php

declare(strict_types=1);

namespace Libok\Migrations;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\Migrations\AbstractMigration;
use Libok\Infrastructure\Persistence\PlatformSql;

abstract class AbstractLibokMigration extends AbstractMigration
{
    public function addSql(string $sql, array $params = [], array $types = []): void
    {
        $rewritten = PlatformSql::rewrite($sql, $this->connection->getDatabasePlatform());
        if ($rewritten === null) {
            return;
        }

        parent::addSql($rewritten, $params, $types);
    }

    /**
     * The role the application connects with. Migrations run as another role.
     */
    protected function applicationRole(): string
    {
        $role = (string) ($_ENV['DB_USER'] ?? '');
        $this->abortIf(
            preg_match('/^[A-Za-z_][A-Za-z0-9_$-]{0,62}$/', $role) !== 1,
            'DB_USER must name the application role.'
        );

        return '"' . $role . '"';
    }

    protected function assertApplicationRoleIsSafe(): void
    {
        $role = trim($this->applicationRole(), '"');
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT EXISTS (
                           SELECT FROM pg_roles r
                           WHERE (r.rolsuper OR r.rolbypassrls OR r.rolcreaterole) AND pg_has_role(a.oid, r.oid, 'MEMBER')
                       ) AS bypasses,
                       EXISTS (
                           SELECT FROM pg_class c
                           WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p')
                             AND pg_has_role(a.oid, c.relowner, 'MEMBER')
                       ) AS owns_tables,
                       pg_has_role(a.oid, current_user, 'MEMBER') AS is_owner
                FROM pg_roles a WHERE a.rolname = ?
                SQL,
            [$role],
        );
        $help = ' This migration changed nothing. Create both roles with database/roles.sql: see "Database roles" in README.md.';
        if ($row === false) {
            $this->abortIf(true, "The application role {$role} (DB_USER) does not exist." . $help);

            return;
        }
        $this->abortIf((bool) $row['bypasses'], "The application role {$role} (DB_USER) can bypass row-level security." . $help);
        $this->abortIf((bool) $row['is_owner'], "The application role {$role} (DB_USER) is, or acts as, the migration role." . $help);
        $this->abortIf((bool) $row['owns_tables'], "The application role {$role} (DB_USER) owns tables." . $help);
    }

    /**
     * TRUNCATE ignores row-level security. An earlier GRANT ALL may have given it on any
     * table, also on those of the product and of Doctrine.
     */
    protected function revokeTruncate(): void
    {
        $role = $this->applicationRole();
        $this->addSql(<<<SQL
            DO \$do\$ DECLARE name regclass; BEGIN
                FOR name IN SELECT oid FROM pg_class
                    WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r', 'p') AND pg_has_role(relowner, 'USAGE')
                LOOP
                    EXECUTE 'REVOKE TRUNCATE ON ' || name || ' FROM PUBLIC, {$role} CASCADE';
                END LOOP;
            END \$do\$
            SQL);
    }

    /**
     * Replaces earlier rights, also those the role passed on to others.
     */
    protected function grantToApplication(string $table, string $privileges): void
    {
        $this->addSql("REVOKE ALL ON {$table} FROM PUBLIC, " . $this->applicationRole() . ' CASCADE');
        $this->addSql("GRANT {$privileges} ON {$table} TO " . $this->applicationRole());
    }

    /**
     * Call it for every new table with an organization_id column: rows of any other
     * organization are refused, to the owner of the table too. Does nothing elsewhere than
     * on PostgreSQL.
     *
     * Forced policies also hide the rows from later data migrations. In those, use
     * ALTER TABLE ... NO FORCE ROW LEVEL SECURITY first, and FORCE again afterwards.
     */
    protected function protectTenantTable(string $table): void
    {
        if (!$this->isPostgreSQL()) {
            return;
        }
        $this->addSql("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        $this->addSql("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        $this->addSql("CREATE POLICY tenant_isolation ON {$table} USING (organization_id = app_organization_id()) WITH CHECK (organization_id = app_organization_id())");
        $this->keepOrganization($table);
        $this->grantToApplication($table, 'SELECT, INSERT, UPDATE, DELETE');
    }

    protected function keepOrganization(string $table): void
    {
        $this->addSql("CREATE TRIGGER keep_organization BEFORE UPDATE ON {$table} FOR EACH ROW WHEN (OLD.organization_id IS DISTINCT FROM NEW.organization_id) EXECUTE FUNCTION app_keep_organization()");
    }

    protected function isMySQL(): bool
    {
        return PlatformSql::isMySQL($this->connection->getDatabasePlatform());
    }

    protected function isPostgreSQL(): bool
    {
        return PlatformSql::isPostgreSQL($this->connection->getDatabasePlatform());
    }

    protected function isSqlite(): bool
    {
        $platform = $this->connection->getDatabasePlatform();

        return $platform instanceof SqlitePlatform
            || str_starts_with($platform->getName(), 'sqlite');
    }
}
