<?php

declare(strict_types=1);

namespace Libok\Application\Contracts;

interface JobHandlerInterface
{
    public function type(): string;

    /**
     * Runs in the organization of the job. Database work must be inside a transaction
     * (EntityManagerInterface::wrapInTransaction()): outside one, no tenant row is visible.
     *
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload): void;
}
