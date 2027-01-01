<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence;

use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Repository\DefaultRepositoryFactory;

/**
 * Doctrine closes an entity manager for good when a write fails. Services keep this
 * object, so a long-running process can replace the closed one inside it.
 *
 * Do not store the result of getRepository(): it belongs to the inner entity manager.
 */
final class ReopeningEntityManager extends EntityManagerDecorator
{
    public function reopenIfClosed(): void
    {
        if ($this->wrapped->isOpen()) {
            return;
        }
        $configuration = $this->wrapped->getConfiguration();
        // The factory caches repositories by object id, and PHP reuses those ids.
        $configuration->setRepositoryFactory(new DefaultRepositoryFactory());
        $this->wrapped = new EntityManager(
            $this->wrapped->getConnection(),
            $configuration,
            $this->wrapped->getEventManager(),
        );
    }
}
