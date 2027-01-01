<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Libok\Infrastructure\Tenancy\TenantContext;

/**
 * Tells PostgreSQL who is acting. The settings are local to the transaction, so commit,
 * rollback and a lost connection all clear them. A query outside a transaction has no
 * organization, and the policies then return no tenant row.
 */
class TenantConnection extends Connection
{
    private ?TenantContext $tenantContext = null;

    public function bindTenantContext(TenantContext $context): void
    {
        $this->tenantContext = $context;
        $context->onChange(function (): void {
            if ($this->isTransactionActive()) {
                $this->applyTenantContext();
            }
        });
    }

    public function beginTransaction()
    {
        $started = parent::beginTransaction();
        if ($this->getTransactionNestingLevel() === 1) {
            try {
                $this->applyTenantContext();
            } catch (\Throwable $error) {
                $this->rollBack();
                throw $error;
            }
        }

        return $started;
    }

    /**
     * Drops whatever transaction an earlier error left open.
     */
    public function rollBackAll(): void
    {
        try {
            while ($this->isTransactionActive()) {
                $this->rollBack();
            }
        } catch (\Throwable) {
            $this->close();
        }
    }

    private function applyTenantContext(): void
    {
        if ($this->tenantContext === null || !PlatformSql::isPostgreSQL($this->getDatabasePlatform())) {
            return;
        }
        $settings = $this->tenantContext->databaseSettings();
        $calls = array_fill(0, count($settings), 'set_config(?, ?, true)');
        $parameters = [];
        foreach ($settings as $name => $value) {
            array_push($parameters, $name, $value);
        }
        $this->executeQuery('SELECT ' . implode(', ', $calls), $parameters)->free();
    }
}
