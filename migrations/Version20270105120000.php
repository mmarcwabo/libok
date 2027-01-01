<?php

declare(strict_types=1);

namespace Libok\Migrations;

/**
 * Sessions that can be ended at once, emailed links, and who chose the password.
 */
final class Version20270105120000 extends AbstractLibokMigration
{
    public function getDescription(): string
    {
        return 'Sessions, account links by email, and who chose the password. Everyone signs in again once.';
    }

    public function up(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        $datetime = $this->isSqlite() ? 'DATETIME' : 'TIMESTAMP(0) WITH TIME ZONE';
        $text = $this->isSqlite() ? 'CLOB' : 'TEXT';

        // Existing accounts keep signing in, but nobody knows who chose their password.
        $this->addSql('ALTER TABLE users ADD COLUMN email_confirmation_pending BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE users ADD COLUMN password_set_by_owner BOOLEAN DEFAULT false NOT NULL');

        $this->addSql("CREATE TABLE user_sessions (id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, ip_address VARCHAR(45) DEFAULT NULL, user_agent VARCHAR(255) DEFAULT NULL, created_at {$datetime} NOT NULL, last_used_at {$datetime} NOT NULL, expires_at {$datetime} NOT NULL, PRIMARY KEY(id), CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE)");
        $this->addSql('CREATE INDEX idx_user_sessions_user ON user_sessions (user_id)');

        $this->addSql("CREATE TABLE account_tokens (id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, purpose VARCHAR(20) NOT NULL, email VARCHAR(255) NOT NULL, token_hash VARCHAR(64) DEFAULT NULL, created_at {$datetime} NOT NULL, expires_at {$datetime} NOT NULL, PRIMARY KEY(id), CONSTRAINT fk_account_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE)");
        $this->addSql('CREATE UNIQUE INDEX uniq_account_tokens_purpose ON account_tokens (user_id, purpose)');
        $this->addSql('CREATE UNIQUE INDEX uniq_account_tokens_token ON account_tokens (token_hash)');

        // Earlier tokens belong to no session, so they cannot be kept.
        if ($this->isSqlite()) {
            // SQLite cannot add a required foreign key to a table.
            $this->addSql('DROP TABLE refresh_tokens');
            $this->addSql("CREATE TABLE refresh_tokens (id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, session_id VARCHAR(36) NOT NULL, token_hash VARCHAR(255) NOT NULL, expires_at {$datetime} NOT NULL, revoked_at {$datetime} DEFAULT NULL, ip_address VARCHAR(45) DEFAULT NULL, user_agent {$text} DEFAULT NULL, created_at {$datetime} NOT NULL, PRIMARY KEY(id), CONSTRAINT FK_refresh_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE, CONSTRAINT fk_refresh_tokens_session FOREIGN KEY (session_id) REFERENCES user_sessions (id) ON DELETE CASCADE)");
            $this->createEarlierIndexes();
        } else {
            $this->addSql('DELETE FROM refresh_tokens');
            $this->addSql('ALTER TABLE refresh_tokens ADD COLUMN session_id VARCHAR(36) NOT NULL');
            $this->addSql('ALTER TABLE refresh_tokens ADD CONSTRAINT fk_refresh_tokens_session FOREIGN KEY (session_id) REFERENCES user_sessions (id) ON DELETE CASCADE');
        }
        $this->addSql('CREATE INDEX idx_refresh_tokens_session ON refresh_tokens (session_id)');

        if (!$this->isPostgreSQL()) {
            return;
        }
        foreach (['user_sessions' => ['created_at', 'last_used_at', 'expires_at'], 'account_tokens' => ['created_at', 'expires_at']] as $table => $columns) {
            foreach ($columns as $column) {
                $this->addSql("COMMENT ON COLUMN {$table}.{$column} IS '(DC2Type:datetimetz_immutable)'");
            }
            $this->grantToApplication($table, 'SELECT, INSERT, UPDATE, DELETE');
        }
    }

    public function down(\Doctrine\DBAL\Schema\Schema $schema): void
    {
        // A sign-up that was never confirmed could not sign in, and the earlier version would let it.
        $this->addSql("UPDATE users SET status = 'suspended' WHERE email_confirmation_pending = true AND status = 'active'");
        if ($this->isSqlite()) {
            $this->addSql('DROP TABLE refresh_tokens');
            $this->addSql('CREATE TABLE refresh_tokens (id VARCHAR(36) NOT NULL, user_id VARCHAR(36) NOT NULL, token_hash VARCHAR(255) NOT NULL, expires_at DATETIME NOT NULL, revoked_at DATETIME DEFAULT NULL, ip_address VARCHAR(45) DEFAULT NULL, user_agent CLOB DEFAULT NULL, created_at DATETIME NOT NULL, PRIMARY KEY(id), CONSTRAINT FK_refresh_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE)');
            $this->createEarlierIndexes();
        } else {
            $this->addSql($this->isMySQL()
                ? 'ALTER TABLE refresh_tokens DROP FOREIGN KEY fk_refresh_tokens_session'
                : 'ALTER TABLE refresh_tokens DROP CONSTRAINT fk_refresh_tokens_session');
            $this->addSql($this->isMySQL()
                ? 'DROP INDEX idx_refresh_tokens_session ON refresh_tokens'
                : 'DROP INDEX idx_refresh_tokens_session');
            $this->addSql('ALTER TABLE refresh_tokens DROP COLUMN session_id');
        }
        $this->addSql('DROP TABLE account_tokens');
        $this->addSql('DROP TABLE user_sessions');
        $this->addSql('ALTER TABLE users DROP COLUMN email_confirmation_pending');
        $this->addSql('ALTER TABLE users DROP COLUMN password_set_by_owner');
    }

    private function createEarlierIndexes(): void
    {
        $this->addSql('CREATE UNIQUE INDEX uniq_refresh_tokens_hash ON refresh_tokens (token_hash)');
        $this->addSql('CREATE INDEX idx_refresh_tokens_user ON refresh_tokens (user_id)');
        $this->addSql('CREATE INDEX idx_refresh_tokens_expires_at ON refresh_tokens (expires_at)');
    }
}
