<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Framework\Core\MiddlewareInterface;
use Libok\Infrastructure\Tenancy\CrossOrganizationAccess;
use Libok\Infrastructure\Tenancy\OrganizationScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One transaction per API request: the change, its audit entry, its outbox events and its
 * idempotency key are saved together or not at all. Anything but a 2xx response is rolled
 * back; what must be kept all the same goes in the AFTER_REFUSAL attribute. It also carries
 * the organization to the database (see TenantConnection).
 */
final class TransactionMiddleware implements MiddlewareInterface
{
    /** A callable, run in a transaction of its own once a refused request is rolled back. */
    public const AFTER_REFUSAL = 'after_refusal';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OrganizationScope $scope,
        private readonly CrossOrganizationAccess $crossOrganization,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $this->crossOrganization->requestStarted();
        $saved = false;
        try {
            $response = $next($request);
            if ($response->isSuccessful()) {
                if ($connection->getTransactionNestingLevel() !== 1) {
                    throw new \LogicException('The request left a transaction open, or ended the one it runs in.');
                }
                $connection->commit();
                $saved = true;
            }

            return $response;
        } finally {
            $this->scope->recover();
            $this->crossOrganization->requestEnded($saved);
            $afterRefusal = $request->attributes->get(self::AFTER_REFUSAL);
            if (!$saved && is_callable($afterRefusal)) {
                $connection->transactional(static fn () => $afterRefusal());
            }
        }
    }
}
