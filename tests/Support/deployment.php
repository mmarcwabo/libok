<?php

declare(strict_types=1);

// Run by MappingCacheTest in a copy of the application: php deployment.php <copy> <warm|write>

use Doctrine\ORM\EntityManagerInterface;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\OrganizationMembership;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Infrastructure\Tenancy\OrganizationScope;
use Symfony\Component\HttpFoundation\Request;
use Tests\Support\TestSession;

require_once __DIR__ . '/TestSession.php';

[, $root, $mode] = $argv;
$application = require $root . '/config/app.php';
$container = require $root . '/config/services.php';
$em = $container->get(EntityManagerInterface::class);

if ($mode === 'warm') {
    $em->getProxyFactory()->generateProxyClasses($em->getMetadataFactory()->getAllMetadata());
    exit(0);
}

$organization = new Organization('Deployed', 'deployed');
$user = new User('Ada', 'ada@example.test', 'unused');
$em->persist($organization);
$em->persist($user);
$em->flush();
$scope = $container->get(OrganizationScope::class);
$scope->run($organization->getId(), static fn () => $em->wrapInTransaction(
    static fn () => $em->persist(new OrganizationMembership(
        $em->find(Organization::class, $organization->getId()),
        $em->find(User::class, $user->getId()),
        MembershipRole::OWNER,
    )),
));

$token = TestSession::accessToken($em->getConnection(), $user->getId(), $user->getRoleNames());
$response = $application->handle(Request::create(
    '/api/v1/items',
    'POST',
    cookies: ['access_token' => $token],
    server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_X_ORGANIZATION' => $organization->getId()],
    content: '{"title":"After the deployment"}',
));
$audited = $scope->run($organization->getId(), static fn () => $em->getConnection()->transactional(
    static fn () => $em->getConnection()->fetchFirstColumn("SELECT organization_id FROM audit_logs WHERE action = 'api.items.create'"),
));

echo json_encode([
    'status' => $response->getStatusCode(),
    'audited' => $audited === [$organization->getId()],
    // Through a proxy that is not loaded yet.
    'email' => $em->getReference(User::class, $user->getId())->getEmail(),
], JSON_THROW_ON_ERROR);
