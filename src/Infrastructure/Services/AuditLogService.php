<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Services;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Domain\Entities\AuditLog;
use Libok\Infrastructure\Tenancy\CrossOrganizationCase;
use Libok\Infrastructure\Tenancy\TenantContext;
use Ramsey\Uuid\Uuid;

class AuditLogService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantContext $context,
    ) {
    }

    /**
     * Saved with the caller's transaction. A failure is not hidden: an unaudited change
     * must not be kept.
     *
     * @param array<string, mixed> $payload
     */
    public function log(
        ?string $userId,
        string $action,
        string $objectType,
        ?string $objectId,
        array $payload = [],
        string $ipAddress = 'unknown',
        string $userAgent = '',
        ?string $requestId = null,
    ): void {
        $log = new AuditLog();
        $log->setId(Uuid::uuid4()->toString());
        $organizationId = $this->context->getOrganizationId();
        $log->recordInOrganization($organizationId);
        $log->setUserId($userId);
        $log->setAction($action);
        $log->setObjectType($objectType);
        $log->setObjectId($objectId);
        $log->setPayload($this->storable($payload));
        $log->setIpAddress($ipAddress);
        $log->setUserAgent($userAgent !== '' ? mb_scrub($userAgent, 'UTF-8') : null);
        $log->setRequestId($requestId);
        $log->setCreatedAt(new \DateTimeImmutable());

        $save = function () use ($log): void {
            $this->em->persist($log);
            $this->em->flush();
        };
        if ($organizationId === null) {
            $this->context->during(CrossOrganizationCase::ACCOUNT_EVENT, $save);
        } else {
            $save();
        }
    }

    /**
     * A client can send bytes that are not text. They must not stop the request.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function storable(array $payload): array
    {
        $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return (array) json_decode((string) $json, true);
    }
}
