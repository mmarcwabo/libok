<?php

declare(strict_types=1);

namespace Tests\Framework;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Domain\Entities\Item;
use Libok\Domain\Entities\Organization;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Domain\Repositories\ItemRepositoryInterface;
use Libok\Infrastructure\Services\JwtService;

/**
 * One application instance serves several requests, as under FrankenPHP or Swoole.
 */
final class PersistentProcessIsolationTest extends KernelTestCase
{
    /** @var array<string, string> organization slug => id */
    private array $organizations = [];

    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = $this->ensureSchema();
        foreach (['worker-a', 'worker-b'] as $slug) {
            $organization = new Organization($slug, $slug);
            $entityManager->persist($organization);
            $entityManager->persist(new User($slug, $slug . '@example.test', 'unused'));
            $entityManager->flush();
            $this->organizations[$slug] = $organization->getId();
            $this->addMembership($organization->getId(), $slug . '@example.test', MembershipRole::OWNER);
        }
    }

    public function testTwoRequestsOfTwoOrganizationsDoNotShareRecords(): void
    {
        $cookiesA = $this->cookiesFor('worker-a');
        $cookiesB = $this->cookiesFor('worker-b');
        $this->sharedApplication = $this->bootApplication();

        $created = $this->jsonRequest('POST', '/api/v1/items', [], $cookiesA, ['title' => 'Secret of A']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $path = '/api/v1/items/' . $this->decode((string) $created->getContent())['data']['id'];

        self::assertSame(200, $this->jsonRequest('GET', $path, [], $cookiesA)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('GET', $path, [], $cookiesB)->getStatusCode());
        self::assertSame(404, $this->jsonRequest('PATCH', $path, [], $cookiesB, ['title' => 'x'])->getStatusCode());
        self::assertSame(404, $this->jsonRequest('DELETE', $path, [], $cookiesB)->getStatusCode());
        $list = $this->decode((string) $this->jsonRequest('GET', '/api/v1/items', [], $cookiesB)->getContent());
        self::assertSame([], $list['data']);
        self::assertSame(0, $list['pagination']['total']);

        $own = $this->jsonRequest('GET', $path, [], $cookiesA);
        self::assertSame('Secret of A', $this->decode((string) $own->getContent())['data']['title']);
    }

    public function testUsersOfTwoOrganizationsAreNotShared(): void
    {
        $cookiesA = $this->cookiesFor('worker-a');
        $cookiesB = $this->cookiesFor('worker-b');
        $this->sharedApplication = $this->bootApplication();

        $listA = $this->decode((string) $this->jsonRequest('GET', '/api/v1/users', [], $cookiesA)->getContent());
        $listB = $this->decode((string) $this->jsonRequest('GET', '/api/v1/users', [], $cookiesB)->getContent());

        self::assertSame(['worker-a@example.test'], array_column($listA['data'], 'email'));
        self::assertSame(['worker-b@example.test'], array_column($listB['data'], 'email'));
        $foreign = '/api/v1/users/' . $listA['data'][0]['id'];
        self::assertSame(404, $this->jsonRequest('GET', $foreign, [], $cookiesB)->getStatusCode());
    }

    public function testARecordLoadedInOneRequestIsReadAgainInTheNext(): void
    {
        $cookies = $this->cookiesFor('worker-a');
        $this->sharedApplication = $this->bootApplication();
        self::assertSame(200, $this->jsonRequest('GET', '/api/v1/me', [], $cookies)->getStatusCode());

        // Plain SQL, as another process would do: the entity manager is not told.
        $this->entityManager()->getConnection()->executeStatement(
            'UPDATE users SET status = ? WHERE email = ?',
            [User::STATUS_SUSPENDED, 'worker-a@example.test'],
        );

        self::assertSame(401, $this->jsonRequest('GET', '/api/v1/me', [], $cookies)->getStatusCode());
    }

    public function testLookupByIdAppliesTheTenantFilterToARecordAlreadyInMemory(): void
    {
        $container = require dirname(__DIR__, 2) . '/config/services.php';
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get(EntityManagerInterface::class);
        /** @var ItemRepositoryInterface $items */
        $items = $container->get(ItemRepositoryInterface::class);

        $item = new Item('In memory');
        $item->setOrganizationId($this->organizations['worker-a']);
        $items->save($item);
        self::assertTrue($entityManager->contains($item));

        $filter = $entityManager->getFilters()->enable('tenant');
        $filter->setParameter('organization_id', $this->organizations['worker-b']);
        self::assertNull($items->findById($item->getId()));

        $filter->setParameter('organization_id', $this->organizations['worker-a']);
        self::assertSame($item, $items->findById($item->getId()));
    }

    /** @return array<string, string> */
    private function cookiesFor(string $slug): array
    {
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['email' => $slug . '@example.test']);
        self::assertInstanceOf(User::class, $user);

        return ['access_token' => (new JwtService())->issueAccessToken($user->getId(), $user->getRoleNames())];
    }
}
