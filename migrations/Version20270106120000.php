<?php

declare(strict_types=1);

namespace Libok\Migrations;

/**
 * Two-factor sign-in, and organizations that require it. Nobody has it yet, so nothing
 * changes for existing accounts and sessions.
 */
final class Version20270106120000 extends AbstractLibokMigration
{
    public function getDescription(): string
    {
        return 'Two-factor sign-in, and organizations that require it.';
    }

    public function up(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        $datetime = $this->isSqlite() ? 'DATETIME' : 'TIMESTAMP(0) WITH TIME ZONE';
        $json = $this->isSqlite() ? 'CLOB' : 'JSON';

        $this->addSql("CREATE TABLE user_two_factor (user_id VARCHAR(36) NOT NULL, secret VARCHAR(255) NOT NULL, recovery_codes {$json} NOT NULL, last_counter INTEGER DEFAULT NULL, created_at {$datetime} NOT NULL, confirmed_at {$datetime} DEFAULT NULL, PRIMARY KEY(user_id), CONSTRAINT fk_user_two_factor_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE)");
        $this->addSql("ALTER TABLE user_sessions ADD COLUMN two_factor_at {$datetime} DEFAULT NULL");
        $this->addSql('ALTER TABLE organizations ADD COLUMN two_factor_required BOOLEAN DEFAULT false NOT NULL');

        if (!$this->isPostgreSQL()) {
            return;
        }
        foreach (['user_two_factor.created_at', 'user_two_factor.confirmed_at', 'user_sessions.two_factor_at'] as $column) {
            $this->addSql("COMMENT ON COLUMN {$column} IS '(DC2Type:datetimetz_immutable)'");
        }
        $this->grantToApplication('user_two_factor', 'SELECT, INSERT, UPDATE, DELETE');
    }

    /**
     * The earlier version does not know the second factor, so it signs these accounts in with
     * the password alone.
     */
    public function down(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        $this->addSql('ALTER TABLE organizations DROP COLUMN two_factor_required');
        $this->addSql('ALTER TABLE user_sessions DROP COLUMN two_factor_at');
        $this->addSql('DROP TABLE user_two_factor');
    }
}
