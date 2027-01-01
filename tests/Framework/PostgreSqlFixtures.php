<?php

declare(strict_types=1);

namespace Tests\Framework;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Repository\DefaultRepositoryFactory;
use Libok\Infrastructure\Tenancy\TenantContext;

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
            self::migrate();
            self::$migrated = true;
        }
        $tables = $connection->fetchFirstColumn(
            "SELECT quote_ident(tablename) FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'"
        );
        $connection->executeStatement('TRUNCATE ' . implode(', ', $tables));
    }

    private static function migrate(): void
    {
        $root = dirname(__DIR__, 2);
        $command = [PHP_BINARY, $root . '/vendor/bin/doctrine-migrations', 'migrations:migrate', '--no-interaction'];
        $environment = array_filter($_ENV, 'is_string') + getenv();
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root, $environment);
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start the migrations.');
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException('The migrations failed: ' . $output);
        }
    }

    private static function shared(): EntityManagerInterface
    {
        return self::$entityManager ??= buildEntityManager(new TenantContext(), [
            'user' => (string) ($_ENV['DB_FIXTURE_USER'] ?? ''),
            'password' => (string) ($_ENV['DB_FIXTURE_PASSWORD'] ?? ''),
        ]);
    }
}
