<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers\Api;

use Libok\Application\Authorization\UserAdministrator;
use Libok\Application\Pagination\PageQuery;
use Libok\Application\UseCases\CreateUserUseCase;
use Libok\Application\UseCases\DeleteUserUseCase;
use Libok\Application\UseCases\FindUserUseCase;
use Libok\Application\UseCases\ListUsersUseCase;
use Libok\Application\UseCases\Membership\CreateMemberUseCase;
use Libok\Application\UseCases\Membership\FindMemberUseCase;
use Libok\Application\UseCases\Membership\ListMembersUseCase;
use Libok\Application\UseCases\Membership\RemoveMemberUseCase;
use Libok\Application\UseCases\Membership\UpdateMemberUseCase;
use Libok\Application\UseCases\UpdateUserUseCase;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Framework\Controllers\BaseController;
use Libok\Framework\Resources\UserResource;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Users of the current organization. Only a platform administrator who names no
 * organization works on all accounts (see UserAdministrationMiddleware).
 */
class UserController extends BaseController
{
    public function __construct(
        private readonly ListUsersUseCase $listUsersUseCase,
        private readonly FindUserUseCase $findUserUseCase,
        private readonly CreateUserUseCase $createUserUseCase,
        private readonly UpdateUserUseCase $updateUserUseCase,
        private readonly DeleteUserUseCase $deleteUserUseCase,
        private readonly ListMembersUseCase $listMembersUseCase,
        private readonly FindMemberUseCase $findMemberUseCase,
        private readonly CreateMemberUseCase $createMemberUseCase,
        private readonly UpdateMemberUseCase $updateMemberUseCase,
        private readonly RemoveMemberUseCase $removeMemberUseCase,
    ) {
    }

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $query = PageQuery::fromRequest($request, ['created_at', 'email', 'name']);
        if ($actor->organization() === null) {
            $result = $this->listUsersUseCase->paginate($query);
            $items = array_map(UserResource::toArray(...), $result['items']);
        } else {
            $result = $this->listMembersUseCase->paginate($actor, $query);
            $items = array_map(UserResource::fromMembership(...), $result['items']);
        }

        return $this->paginated($items, $result['total'], $query->page, $query->perPage);
    }

    public function show(Request $request): Response
    {
        $actor = $this->actor($request);
        $id = (string) $request->attributes->get('id', '');
        if ($actor->organization() === null) {
            $user = $this->findUserUseCase->execute($id);
            $data = $user === null ? null : UserResource::toArray($user);
        } else {
            $membership = $this->findMemberUseCase->execute($actor, $id);
            $data = $membership === null ? null : UserResource::fromMembership($membership);
        }

        return $data === null ? $this->error('Resource not found.', 404) : $this->json($data);
    }

    public function store(Request $request): Response
    {
        $actor = $this->actor($request);

        try {
            $roles = $this->platformRoles($request);
            $role = $this->membershipRole($request);
            $name = $this->text($request, 'name') ?? '';
            $email = $this->text($request, 'email') ?? '';
            $password = $this->text($request, 'password') ?? '';

            if ($actor->organization() === null) {
                if ($role !== null) {
                    throw new \InvalidArgumentException('A role requires an organization.');
                }
                $data = UserResource::toArray($this->createUserUseCase->execute($name, $email, $password, $roles));
            } else {
                $data = UserResource::fromMembership($this->createMemberUseCase->execute(
                    $actor,
                    $name,
                    $email,
                    $password,
                    $role,
                    $roles,
                ));
            }

            return $this->json($data, 201, 'User created.');
        } catch (\InvalidArgumentException $e) {
            return $this->invalid($e);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), 403);
        }
    }

    public function update(Request $request): Response
    {
        $actor = $this->actor($request);
        $id = (string) $request->attributes->get('id', '');

        try {
            $actor->assertCanGrantPlatformRoles($this->platformRoles($request));
            $role = $this->membershipRole($request);
            if ($actor->organization() === null) {
                if ($role !== null) {
                    throw new \InvalidArgumentException('A role requires an organization.');
                }
                $user = $this->updateUserUseCase->execute(
                    $id,
                    $this->text($request, 'name') ?? '',
                    $this->text($request, 'email') ?? '',
                );
                $data = $user === null ? null : UserResource::toArray($user);
            } else {
                $membership = $this->updateMemberUseCase->execute(
                    $actor,
                    $id,
                    $this->text($request, 'name'),
                    $this->text($request, 'email'),
                    $role,
                );
                $data = $membership === null ? null : UserResource::fromMembership($membership);
            }
        } catch (\InvalidArgumentException $e) {
            return $this->invalid($e);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), 403);
        }

        return $data === null
            ? $this->error('Resource not found.', 404)
            : $this->json($data, 200, 'User updated.');
    }

    public function destroy(Request $request): Response
    {
        $actor = $this->actor($request);
        $id = (string) $request->attributes->get('id', '');
        $actorId = $request->attributes->get('auth_user_id');
        if (is_string($actorId) && $actorId === $id) {
            return $this->error('You cannot delete your own account.', 409, 'conflict');
        }

        try {
            $removed = $actor->organization() === null
                ? $this->deleteUserUseCase->execute($id)
                : $this->removeMemberUseCase->execute($actor, $id);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), 403);
        }

        return $removed
            ? new Response('', 204, ['Cache-Control' => 'no-store'])
            : $this->error('Resource not found.', 404);
    }

    private function actor(Request $request): UserAdministrator
    {
        $actor = $request->attributes->get('user_administrator');

        return $actor instanceof UserAdministrator
            ? $actor
            : throw new \LogicException('The user_administration middleware is required.');
    }

    private function text(Request $request, string $field): ?string
    {
        $value = $request->request->all()[$field] ?? null;
        if ($value !== null && !is_scalar($value)) {
            throw new \InvalidArgumentException(ucfirst($field) . ' must be a string.');
        }
        if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            throw new \InvalidArgumentException(ucfirst($field) . ' must be valid text.');
        }

        return $value === null ? null : (string) $value;
    }

    /**
     * @return list<string>
     */
    private function platformRoles(Request $request): array
    {
        $roles = $request->request->all()['roles'] ?? [User::ROLE_MEMBER];
        if (!is_array($roles)) {
            throw new \InvalidArgumentException('Roles must be an array.');
        }

        return array_values(array_filter($roles, 'is_string'));
    }

    /**
     * 'role' names a built-in role, 'role_id' a custom one.
     */
    private function membershipRole(Request $request): string|MembershipRole|null
    {
        $role = $request->request->all()['role'] ?? null;
        $roleId = $request->request->all()['role_id'] ?? null;
        if ($role !== null && $roleId !== null) {
            throw new \InvalidArgumentException('Send either role or role_id.');
        }
        if ($roleId !== null) {
            return is_string($roleId) && mb_check_encoding($roleId, 'UTF-8') ? $roleId : throw new \InvalidArgumentException('Unknown organization role.');
        }
        if ($role === null) {
            return null;
        }

        return (is_string($role) ? MembershipRole::tryFrom($role) : null)
            ?? throw new \InvalidArgumentException('Unknown organization role.');
    }

    private function invalid(\InvalidArgumentException $e): Response
    {
        return $this->error($e->getMessage(), str_contains($e->getMessage(), 'already exists') ? 409 : 400);
    }
}
