<?php

declare(strict_types=1);

namespace Libok\Migrations;

/**
 * Row-level security. Stops before any change if an item has no valid organization, or if
 * the application role (DB_USER) is missing or could bypass the policies.
 */
final class Version20270102120000 extends AbstractLibokMigration
{
    public function getDescription(): string
    {
        return 'Isolate organizations in the database: mandatory organization, policies, tenant references.';
    }

    public function up(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        $orphans = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM items WHERE organization_id IS NULL OR organization_id NOT IN (SELECT id FROM organizations)'
        );
        $this->abortIf(
            $orphans > 0,
            $orphans . ' item(s) have no valid organization. This migration changed nothing. List them with: '
            . 'SELECT id, title, organization_id FROM items WHERE organization_id IS NULL OR organization_id NOT IN (SELECT id FROM organizations); '
            . "then give each one an owner (UPDATE items SET organization_id = '<organization id>' WHERE id = '<item id>') or delete it, and migrate again."
        );
        if ($this->isPostgreSQL()) {
            $this->assertApplicationRoleIsSafe();
        }

        // Keys older than this change could name an organization by slug. They expire in a day.
        $this->addSql("DELETE FROM idempotency_keys WHERE organization_id <> '' AND organization_id NOT IN (SELECT id FROM organizations)");

        $datetime = $this->isSqlite() ? 'DATETIME' : 'TIMESTAMP(0) WITH TIME ZONE';
        $text = $this->isSqlite() ? 'CLOB' : 'TEXT';

        $this->addSql('ALTER TABLE audit_logs ADD organization_id VARCHAR(36) DEFAULT NULL');
        if (!$this->isSqlite()) {
            // X-Request-ID may hold 128 characters. SQLite does not check lengths.
            $this->addSql($this->isMySQL()
                ? 'ALTER TABLE audit_logs MODIFY request_id VARCHAR(128) DEFAULT NULL'
                : 'ALTER TABLE audit_logs ALTER request_id TYPE VARCHAR(128)');
        }
        $this->addSql("UPDATE outbox_events SET organization_id = NULL WHERE organization_id = ''");
        $this->addSql('CREATE INDEX idx_audit_logs_organization_created_at ON audit_logs (organization_id, created_at)');

        if ($this->isSqlite()) {
            // SQLite cannot change a column: copy the table.
            $this->addSql('CREATE TABLE items_new (id VARCHAR(36) NOT NULL, title VARCHAR(255) NOT NULL, organization_id VARCHAR(36) NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY(id), CONSTRAINT fk_items_organization FOREIGN KEY (organization_id) REFERENCES organizations (id) ON DELETE RESTRICT)');
            $this->addSql('INSERT INTO items_new (id, title, organization_id, created_at) SELECT id, title, organization_id, created_at FROM items');
            $this->addSql('DROP TABLE items');
            $this->addSql('ALTER TABLE items_new RENAME TO items');
            $this->addSql('CREATE INDEX idx_items_organization_created_at ON items (organization_id, created_at)');
        } else {
            $this->addSql($this->isMySQL()
                ? 'ALTER TABLE items MODIFY organization_id VARCHAR(36) NOT NULL'
                : 'ALTER TABLE items ALTER organization_id SET NOT NULL');
            $this->addSql('ALTER TABLE items ALTER organization_id DROP DEFAULT');
            $this->addSql('ALTER TABLE items ADD CONSTRAINT fk_items_organization FOREIGN KEY (organization_id) REFERENCES organizations (id) ON DELETE RESTRICT');
        }
        $this->addSql('CREATE UNIQUE INDEX uniq_items_organization_id ON items (organization_id, id)');

        $this->addSql("CREATE TABLE item_notes (id VARCHAR(36) NOT NULL, organization_id VARCHAR(36) NOT NULL, item_id VARCHAR(36) NOT NULL, body {$text} NOT NULL, created_at {$datetime} NOT NULL, PRIMARY KEY(id), CONSTRAINT fk_item_notes_organization FOREIGN KEY (organization_id) REFERENCES organizations (id) ON DELETE RESTRICT, CONSTRAINT fk_item_notes_item_id FOREIGN KEY (organization_id, item_id) REFERENCES items (organization_id, id) ON DELETE CASCADE)");
        $this->addSql('CREATE INDEX idx_item_notes_item ON item_notes (organization_id, item_id)');

        if (!$this->isPostgreSQL()) {
            return;
        }
        $this->addSql("COMMENT ON COLUMN item_notes.created_at IS '(DC2Type:datetimetz_immutable)'");

        foreach ([
            'app_organization_id' => 'app.organization_id',
            'app_user_id' => 'app.user_id',
            'app_cross_organization_case' => 'app.cross_organization_case',
            'app_cross_organization_subject' => 'app.cross_organization_subject',
        ] as $function => $setting) {
            // A setting that was local to an earlier transaction reads back as ''.
            $this->addSql("CREATE FUNCTION {$function}() RETURNS text LANGUAGE sql STABLE AS \$f\$ SELECT NULLIF(current_setting('{$setting}', true), '') \$f\$");
        }
        $this->addSql("CREATE FUNCTION app_keep_organization() RETURNS trigger LANGUAGE plpgsql AS \$f\$ BEGIN RAISE EXCEPTION 'A row cannot move to another organization.' USING ERRCODE = 'insufficient_privilege'; END \$f\$");

        $this->addSql('GRANT USAGE ON SCHEMA public TO ' . $this->applicationRole());
        $this->revokeTruncate();
        $this->grantToApplication('users', 'SELECT, INSERT, UPDATE, DELETE');
        $this->grantToApplication('refresh_tokens', 'SELECT, INSERT, UPDATE, DELETE');
        $this->grantToApplication('organizations', 'SELECT, INSERT, UPDATE');

        $this->protectTenantTable('items');
        $this->protectTenantTable('item_notes');

        $this->protectTenantTable('organization_memberships');
        $this->addSql('CREATE POLICY own_memberships ON organization_memberships FOR SELECT USING (app_organization_id() IS NULL AND user_id = app_user_id())');
        $this->addSql("CREATE POLICY account_usage ON organization_memberships FOR SELECT USING (app_cross_organization_case() = 'account_usage' AND user_id = app_cross_organization_subject())");

        $this->protectTenantTable('outbox_events');
        // Such an event would fail every time it is claimed, and block the ones after it.
        $this->addSql("ALTER TABLE outbox_events ADD CONSTRAINT chk_outbox_events_readable CHECK (organization_id <> '' AND json_typeof(payload) IN ('array', 'object')) NOT VALID");
        $this->addSql("CREATE POLICY outbox_dispatch_read ON outbox_events FOR SELECT USING (app_cross_organization_case() = 'outbox_dispatch' AND status IN ('pending', 'processing'))");
        $this->addSql("CREATE POLICY outbox_dispatch_claim ON outbox_events FOR UPDATE USING (app_cross_organization_case() = 'outbox_dispatch' AND status = 'pending') WITH CHECK (app_cross_organization_case() = 'outbox_dispatch' AND status = 'processing')");
        $this->addSql("CREATE POLICY account_event ON outbox_events USING (organization_id IS NULL AND app_cross_organization_case() = 'account_event') WITH CHECK (organization_id IS NULL AND app_cross_organization_case() = 'account_event')");

        $this->protectTenantTable('idempotency_keys');
        $this->addSql("CREATE POLICY account_event ON idempotency_keys USING (organization_id = '' AND app_cross_organization_case() = 'account_event') WITH CHECK (organization_id = '' AND app_cross_organization_case() = 'account_event')");

        // The audit log is append-only for the application: no policy and no right to change or delete.
        $this->addSql('ALTER TABLE audit_logs ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE audit_logs FORCE ROW LEVEL SECURITY');
        $this->addSql('CREATE POLICY tenant_read ON audit_logs FOR SELECT USING (organization_id = app_organization_id())');
        $this->addSql('CREATE POLICY tenant_append ON audit_logs FOR INSERT WITH CHECK (organization_id = app_organization_id())');
        $this->addSql("CREATE POLICY account_event ON audit_logs FOR INSERT WITH CHECK (organization_id IS NULL AND app_cross_organization_case() = 'account_event')");
        $this->keepOrganization('audit_logs');
        $this->grantToApplication('audit_logs', 'SELECT, INSERT');
    }

    public function down(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        $this->abortIf($this->isSqlite(), 'Not reversible on SQLite: restore a copy of the file.');
        if ($this->isPostgreSQL()) {
            foreach ([
                'items' => ['tenant_isolation'],
                'item_notes' => ['tenant_isolation'],
                'organization_memberships' => ['tenant_isolation', 'own_memberships', 'account_usage'],
                'outbox_events' => ['tenant_isolation', 'outbox_dispatch_read', 'outbox_dispatch_claim', 'account_event'],
                'idempotency_keys' => ['tenant_isolation', 'account_event'],
                'audit_logs' => ['tenant_read', 'tenant_append', 'account_event'],
            ] as $table => $policies) {
                foreach ($policies as $policy) {
                    $this->addSql("DROP POLICY {$policy} ON {$table}");
                }
                $this->addSql("DROP TRIGGER keep_organization ON {$table}");
                $this->addSql("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
                $this->addSql("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
            }
            foreach (['app_organization_id', 'app_user_id', 'app_cross_organization_case', 'app_cross_organization_subject', 'app_keep_organization'] as $function) {
                $this->addSql("DROP FUNCTION {$function}()");
            }
            $this->addSql('ALTER TABLE outbox_events DROP CONSTRAINT chk_outbox_events_readable');
            // The previous release updates no audit entry either, but its role could.
            $this->grantToApplication('audit_logs', 'SELECT, INSERT, UPDATE, DELETE');
        }
        $this->addSql('DROP TABLE item_notes');
        $this->addSql($this->isMySQL() ? 'ALTER TABLE items DROP FOREIGN KEY fk_items_organization' : 'ALTER TABLE items DROP CONSTRAINT fk_items_organization');
        $this->addSql($this->isMySQL() ? 'DROP INDEX uniq_items_organization_id ON items' : 'DROP INDEX uniq_items_organization_id');
        $this->addSql($this->isMySQL() ? 'ALTER TABLE items MODIFY organization_id VARCHAR(36) DEFAULT NULL' : 'ALTER TABLE items ALTER organization_id DROP NOT NULL');
        $this->addSql($this->isMySQL() ? 'DROP INDEX idx_audit_logs_organization_created_at ON audit_logs' : 'DROP INDEX idx_audit_logs_organization_created_at');
        // request_id stays wider: shortening it could fail on stored values.
        $this->addSql('ALTER TABLE audit_logs DROP COLUMN organization_id');
    }
}
