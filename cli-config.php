<?php

declare(strict_types=1);

require_once __DIR__ . '/config/bootstrap.php';

use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\PhpFile;
use Doctrine\Migrations\DependencyFactory;

require __DIR__ . '/config/services.php';

$em = buildMigrationEntityManager();

$config = new PhpFile(__DIR__ . '/config/migrations.php');

return DependencyFactory::fromEntityManager($config, new ExistingEntityManager($em));
