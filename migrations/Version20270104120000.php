<?php

declare(strict_types=1);

namespace Libok\Migrations;

/**
 * Invitations to an organization.
 */
final class Version20270104120000 extends AbstractLibokMigration
{
    public function getDescription(): string
    {
        return 'Invitations to an organization.';
    }

    public function up(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        if ($this->isPostgreSQL()) {
            $this->assertApplicationRoleIsSafe();
        }
        $datetime = $this->isSqlite() ? 'DATETIME' : 'TIMESTAMP(0) WITH TIME ZONE';
        $this->addSql("CREATE TABLE organization_invitations (id VARCHAR(36) NOT NULL, organization_id VARCHAR(36) NOT NULL, email VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL, role_id VARCHAR(36) DEFAULT NULL, invited_by VARCHAR(36) NOT NULL, token_hash VARCHAR(64) DEFAULT NULL, mailing_id VARCHAR(36) NOT NULL, created_at {$datetime} NOT NULL, expires_at {$datetime} NOT NULL, sent_at {$datetime} DEFAULT NULL, PRIMARY KEY(id), CONSTRAINT fk_organization_invitations_organization FOREIGN KEY (organization_id) REFERENCES organizations (id) ON DELETE RESTRICT, CONSTRAINT fk_organization_invitations_role_id FOREIGN KEY (organization_id, role_id) REFERENCES organization_roles (organization_id, id) ON DELETE RESTRICT, CONSTRAINT fk_organization_invitations_inviter FOREIGN KEY (invited_by) REFERENCES users (id) ON DELETE CASCADE)");
        $this->addSql('CREATE UNIQUE INDEX uniq_organization_invitations_email ON organization_invitations (organization_id, email)');
        $this->addSql('CREATE UNIQUE INDEX uniq_organization_invitations_token ON organization_invitations (token_hash)');
        $this->addSql('CREATE INDEX idx_organization_invitations_role ON organization_invitations (organization_id, role_id)');
        $this->addSql('CREATE INDEX idx_organization_invitations_inviter ON organization_invitations (invited_by)');

        if (!$this->isPostgreSQL()) {
            return;
        }
        foreach (['created_at', 'expires_at', 'sent_at'] as $column) {
            $this->addSql("COMMENT ON COLUMN organization_invitations.{$column} IS '(DC2Type:datetimetz_immutable)'");
        }
        $this->protectTenantTable('organization_invitations');
        // The person invited knows the token, not the organization. Only the row of that token shows.
        $this->addSql("CREATE POLICY invitation ON organization_invitations FOR SELECT USING (app_cross_organization_case() = 'invitation' AND token_hash = app_cross_organization_subject())");
    }

    public function down(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        $this->addSql('DROP TABLE organization_invitations');
    }
}
