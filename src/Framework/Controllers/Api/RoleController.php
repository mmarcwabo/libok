<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers\Api;

use Libok\Application\Authorization\PermissionCatalog;
use Libok\Application\Authorization\UserAdministrator;
use Libok\Application\UseCases\Role\CreateRoleUseCase;
use Libok\Application\UseCases\Role\DeleteRoleUseCase;
use Libok\Application\UseCases\Role\FindRoleUseCase;
use Libok\Application\UseCases\Role\ListRolesUseCase;
use Libok\Application\UseCases\Role\UpdateRoleUseCase;
use Libok\Domain\Entities\OrganizationRole;
use Libok\Domain\Enums\MembershipRole;
use Libok\Framework\Controllers\BaseController;
use Libok\Framework\Resources\RoleResource;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Roles of the current organization. A platform administrator must name one.
 */
final class RoleController extends BaseController
{
    public function __construct(
        private readonly PermissionCatalog $catalog,
        private readonly ListRolesUseCase $listRoles,
        private readonly FindRoleUseCase $findRole,
        private readonly CreateRoleUseCase $createRole,
        private readonly UpdateRoleUseCase $updateRole,
        private readonly DeleteRoleUseCase $deleteRole,
    ) {
    }

    public function permissions(Request $request): Response
    {
        return $this->json($this->catalog->all());
    }

    public function index(Request $request): Response
    {
        return $this->inOrganization($request, fn (): Response => $this->json([
            ...array_map(fn (MembershipRole $role): array => RoleResource::builtIn($role, $this->catalog), MembershipRole::cases()),
            ...array_map($this->resource(...), $this->listRoles->execute()),
        ]));
    }

    public function show(Request $request): Response
    {
        return $this->inOrganization($request, function () use ($request): Response {
            $role = $this->findRole->execute($this->id($request));

            return $role === null ? $this->error('Resource not found.', 404) : $this->json($this->resource($role));
        });
    }

    public function store(Request $request): Response
    {
        return $this->inOrganization($request, function (UserAdministrator $actor) use ($request): Response {
            $level = $request->request->all()['level'] ?? MembershipRole::MEMBER->value;
            $role = $this->createRole->execute(
                $actor,
                $this->name($request) ?? '',
                (is_string($level) ? MembershipRole::tryFrom($level) : null)
                    ?? throw new \InvalidArgumentException('Unknown level.'),
                $this->permissionList($request) ?? [],
            );

            return $this->json($this->resource($role), 201, 'Role created.');
        });
    }

    public function update(Request $request): Response
    {
        return $this->inOrganization($request, function (UserAdministrator $actor) use ($request): Response {
            if (array_key_exists('level', $request->request->all())) {
                throw new \InvalidArgumentException('The level of a role cannot change. Create another role.');
            }
            $role = $this->updateRole->execute(
                $actor,
                $this->id($request),
                $this->name($request),
                $this->permissionList($request),
            );

            return $role === null
                ? $this->error('Resource not found.', 404)
                : $this->json($this->resource($role), 200, 'Role updated.');
        });
    }

    public function destroy(Request $request): Response
    {
        return $this->inOrganization($request, fn (UserAdministrator $actor): Response => $this->deleteRole->execute($actor, $this->id($request))
            ? new Response('', 204, ['Cache-Control' => 'no-store'])
            : $this->error('Resource not found.', 404));
    }

    /**
     * @param callable(UserAdministrator): Response $work
     */
    private function inOrganization(Request $request, callable $work): Response
    {
        $actor = $request->attributes->get('user_administrator');
        if (!$actor instanceof UserAdministrator) {
            throw new \LogicException('The user_administration middleware is required.');
        }
        if ($actor->organization() === null) {
            return $this->error('The X-Organization header is required.', 400);
        }
        try {
            return $work($actor);
        } catch (\InvalidArgumentException $e) {
            $conflict = str_contains($e->getMessage(), 'already exists') || str_contains($e->getMessage(), 'still have');

            return $this->error($e->getMessage(), $conflict ? 409 : 400);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), 403);
        }
    }

    /** @return array<string, mixed> */
    private function resource(OrganizationRole $role): array
    {
        return RoleResource::toArray($role, $this->catalog);
    }

    private function id(Request $request): string
    {
        return (string) $request->attributes->get('id', '');
    }

    private function name(Request $request): ?string
    {
        $name = $request->request->all()['name'] ?? null;
        if ($name !== null && !is_string($name)) {
            throw new \InvalidArgumentException('Name must be a string.');
        }
        if ($name !== null && !mb_check_encoding($name, 'UTF-8')) {
            throw new \InvalidArgumentException('Name must be valid text.');
        }

        return $name;
    }

    /** @return list<string>|null */
    private function permissionList(Request $request): ?array
    {
        $permissions = $request->request->all()['permissions'] ?? null;
        if ($permissions === null) {
            return null;
        }
        if (!is_array($permissions) || array_filter($permissions, 'is_string') !== $permissions) {
            throw new \InvalidArgumentException('Permissions must be a list of names.');
        }

        return array_values($permissions);
    }
}
