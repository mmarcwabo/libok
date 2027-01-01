<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\ObjectStorageInterface;
use Libok\Infrastructure\Persistence\PlatformSql;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class HealthController extends BaseController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ObjectStorageInterface $storage,
    ) {
    }

    public function live(Request $request): Response
    {
        return $this->json(['status' => 'ok']);
    }

    public function ready(Request $request): Response
    {
        $checks = ['database' => false, 'storage' => false];
        $errors = [];
        try {
            $this->entityManager->getConnection()->executeQuery('SELECT 1')->fetchOne();
            $checks['database'] = true;
        } catch (\Throwable $e) {
            $errors['database'] = $e->getMessage();
        }
        try {
            $unsafe = $checks['database'] ? $this->unsafeDatabaseRole() : null;
            if ($unsafe !== null) {
                $checks['database_role'] = $unsafe === '';
                if ($unsafe !== '') {
                    $errors['database_role'] = $unsafe;
                }
            }
        } catch (\Throwable $e) {
            $checks['database_role'] = false;
            $errors['database_role'] = $e->getMessage();
        }
        try {
            $checks['storage'] = $this->storage->isReady();
        } catch (\Throwable $e) {
            $errors['storage'] = $e->getMessage();
        }

        $ready = !in_array(false, $checks, true);
        $payload = [
            'status' => $ready ? 'ready' : 'not_ready',
            'checks' => array_map(static fn (bool $ok): string => $ok ? 'ok' : 'failed', $checks),
            'driver' => (string) ($_ENV['DB_DRIVER'] ?? 'pdo_pgsql'),
        ];
        $debug = filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($debug && $errors !== []) {
            $payload['errors'] = $errors;
        }

        if ($ready) {
            return $this->json($payload);
        }

        return new Response(
            json_encode([
                'success' => false,
                'message' => 'Service unavailable.',
                'code' => 'health.not_ready',
                'data' => $payload,
            ], JSON_UNESCAPED_SLASHES),
            503,
            [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'no-store',
            ]
        );
    }

    /**
     * Row-level security protects nothing when the application connects with a role that
     * owns the tables or may bypass it, as TRUNCATE does. Returns the reason, an empty
     * string if the role is safe, or null on engines without row-level security.
     */
    private function unsafeDatabaseRole(): ?string
    {
        $connection = $this->entityManager->getConnection();
        if (!PlatformSql::isPostgreSQL($connection->getDatabasePlatform())) {
            return null;
        }

        return (string) $connection->fetchOne(<<<'SQL'
            SELECT CASE WHEN EXISTS (
                SELECT FROM pg_roles r
                WHERE (r.rolsuper OR r.rolbypassrls OR r.rolcreaterole) AND pg_has_role(current_user, r.oid, 'MEMBER')
            ) THEN 'DB_USER can bypass row-level security, or create roles that can.' ELSE (
                SELECT 'DB_USER owns or can truncate: ' || string_agg(c.relname, ', ' ORDER BY c.relname)
                FROM pg_class c
                WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p')
                  AND (pg_has_role(current_user, c.relowner, 'MEMBER') OR has_table_privilege(c.oid, 'TRUNCATE'))
            ) END
            SQL);
    }
}
