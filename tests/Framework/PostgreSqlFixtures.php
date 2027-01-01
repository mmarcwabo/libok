<?php

declare(strict_types=1);

namespace Tests\Framework;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Repository\DefaultRepositoryFactory;
use Libok\Infrastructure\Tenancy\TenantContext;
use Tests\Support\Command;

/**
 * Prepares and inspects the database with an administrator role, which bypasses the
 * policies. The application under test never uses it: it connects as DB_USER.
 */
final class PostgreSqlFixtures
{
    private static ?EntityManagerInterface $entityManager = null;
    private static bool $migrated = false;

    public static function connection(): Connection
    {
        return self::shared()->getConnection();
    }

    /**
     * A new one each time, on one connection, as separate processes would have.
     */
    public static function entityManager(): EntityManagerInterface
    {
        $shared = self::shared();
        $configuration = clone $shared->getConfiguration();
        $configuration->setRepositoryFactory(new DefaultRepositoryFactory());

        return new EntityManager($shared->getConnection(), $configuration, $shared->getEventManager());
    }

    /**
     * The schema comes from the real migrations, run by the migration role.
     */
    public static function reset(): void
    {
        $connection = self::connection();
        if (!self::$migrated) {
            $owner = $connection->quoteIdentifier((string) ($_ENV['DB_MIGRATION_USER'] ?? ''));
            $connection->executeStatement('DROP SCHEMA public CASCADE');
            $connection->executeStatement('CREATE SCHEMA public AUTHORIZATION ' . $owner);
            Command::migrate();
            self::$migrated = true;
        }
        $tables = $connection->fetchFirstColumn(
            "SELECT quote_ident(tablename) FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'"
        );
        $connection->executeStatement('TRUNCATE ' . implode(', ', $tables));
    }

    private static function shared(): EntityManagerInterface
    {
        return self::$entityManager ??= buildEntityManager(new TenantContext(), [
            'user' => (string) ($_ENV['DB_FIXTURE_USER'] ?? ''),
            'password' => (string) ($_ENV['DB_FIXTURE_PASSWORD'] ?? ''),
        ]);
    }
}
