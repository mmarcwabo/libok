<?php

declare(strict_types=1);

namespace Tests\PostgreSQL;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\Contracts\MailerInterface;
use Libok\Infrastructure\Tenancy\TenantContext;

/**
 * Notes what the database shows while an outbox event is handled.
 */
final class InspectingMailer implements MailerInterface
{
    /** @var array<string, array{string|null, list<string>}> */
    public array $seen = [];
    public ?string $failFor = null;
    public bool $leaveOpen = false;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantContext $context,
    ) {
    }

    public function sendWelcomeNow(string $to, string $name): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        /** @var list<string> $titles */
        $titles = $connection->fetchFirstColumn('SELECT title FROM items');
        $this->seen[$to] = [$this->context->getOrganizationId(), $titles];
        if ($to === $this->failFor) {
            // Leaves the transaction open and aborted, as careless code would.
            $connection->executeStatement('SELECT 1/0');
        }
        if (!$this->leaveOpen) {
            $connection->commit();
        }
    }

    public function sendWelcome(string $to, string $name): void
    {
        $this->sendWelcomeNow($to, $name);
    }

    public function send(string $to, string $toName, string $subject, string $htmlBody, ?string $textBody = null): void
    {
    }

    public function sendNow(string $to, string $toName, string $subject, string $htmlBody, ?string $textBody = null): void
    {
    }
}
