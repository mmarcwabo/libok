<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers\Api;

use Libok\Application\Authorization\UserAdministrator;
use Libok\Application\Pagination\PageQuery;
use Libok\Application\UseCases\Account\OwnPasswordRequiredException;
use Libok\Application\UseCases\Invitation\AcceptInvitationUseCase;
use Libok\Application\UseCases\Invitation\CancelInvitationUseCase;
use Libok\Application\UseCases\Invitation\CreateInvitationUseCase;
use Libok\Application\UseCases\Invitation\ListInvitationsUseCase;
use Libok\Application\UseCases\Invitation\OpenInvitationUseCase;
use Libok\Application\UseCases\Invitation\ResendInvitationUseCase;
use Libok\Application\UseCases\Invitation\SignInRequiredException;
use Libok\Application\UseCases\Invitation\TooManyInvitationsException;
use Libok\Domain\Entities\User;
use Libok\Domain\Enums\MembershipRole;
use Libok\Framework\Controllers\BaseController;
use Libok\Framework\Resources\InvitationResource;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Invitations of the current organization, and the two public routes for the person invited.
 */
final class InvitationController extends BaseController
{
    public function __construct(
        private readonly ListInvitationsUseCase $listInvitations,
        private readonly CreateInvitationUseCase $createInvitation,
        private readonly ResendInvitationUseCase $resendInvitation,
        private readonly CancelInvitationUseCase $cancelInvitation,
        private readonly OpenInvitationUseCase $openInvitation,
        private readonly AcceptInvitationUseCase $acceptInvitation,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->inOrganization($request, function () use ($request): Response {
            $query = PageQuery::fromRequest($request);
            $result = $this->listInvitations->paginate($query);

            return $this->paginated(
                array_map(InvitationResource::toArray(...), $result['items']),
                $result['total'],
                $query->page,
                $query->perPage,
            );
        });
    }

    public function store(Request $request): Response
    {
        return $this->inOrganization($request, fn (UserAdministrator $actor, User $user): Response => $this->json(
            InvitationResource::toArray($this->createInvitation->execute(
                $actor,
                $user,
                $this->text($request, 'email'),
                $this->role($request),
            )),
            201,
            'Invitation created.',
        ));
    }

    public function resend(Request $request): Response
    {
        return $this->inOrganization($request, function (UserAdministrator $actor, User $user) use ($request): Response {
            $request->attributes->set('audit_action', 'api.invitations.resend');
            $invitation = $this->resendInvitation->execute($actor, $user, $this->id($request));

            return $invitation === null
                ? $this->error('Resource not found.', 404)
                : $this->json(InvitationResource::toArray($invitation), 200, 'Invitation sent again.');
        });
    }

    public function destroy(Request $request): Response
    {
        return $this->inOrganization($request, fn (UserAdministrator $actor): Response => $this->cancelInvitation->execute($actor, $this->id($request))
            ? new Response('', 204, ['Cache-Control' => 'no-store'])
            : $this->error('Resource not found.', 404));
    }

    /**
     * Public. A POST, so that the token is in no address and no log.
     */
    public function lookup(Request $request): Response
    {
        $open = $this->openInvitation->execute($this->token($request));
        if ($open === null) {
            return $this->unusable();
        }
        $request->attributes->set('audit_action', 'api.invitations.lookup');
        $request->attributes->set('audit_object_id', $open->invitation->getId());

        return $this->json([
            'organization_name' => $open->organization->getName(),
            'email' => $open->invitation->getEmail(),
            'expires_at' => $open->invitation->getExpiresAt()->format(\DateTimeInterface::ATOM),
            // The token came by email, so this is said to the owner of the address only.
            'account_exists' => $open->account !== null,
        ]);
    }

    /**
     * Public for someone without an account. Otherwise the person must be signed in.
     */
    public function accept(Request $request): Response
    {
        $signedIn = $request->attributes->get('auth_user');
        try {
            $accepted = $this->acceptInvitation->execute(
                $this->token($request),
                $signedIn instanceof User ? $signedIn : null,
                $this->text($request, 'name'),
                $this->text($request, 'password'),
            );
        } catch (SignInRequiredException $e) {
            return $this->error($e->getMessage(), 403, 'invitation.sign_in_required');
        } catch (OwnPasswordRequiredException $e) {
            return $this->error($e->getMessage(), 403, 'invitation.own_password_required');
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), 403);
        } catch (\InvalidArgumentException $e) {
            return $this->invalid($e);
        }

        if ($accepted === null) {
            return $this->unusable();
        }
        [$membership, $open] = $accepted;
        $request->attributes->set('audit_action', 'api.invitations.accept');
        $request->attributes->set('audit_object_id', $open->invitation->getId());
        $request->attributes->set('auth_user_id', $membership->getUser()->getId());

        return $this->json([
            'organization' => [
                'id' => $open->organization->getId(),
                'slug' => $open->organization->getSlug(),
                'name' => $open->organization->getName(),
            ],
            'account_created' => $open->account === null,
        ], 200, 'Invitation accepted.');
    }

    /**
     * @param callable(UserAdministrator, User): Response $work
     */
    private function inOrganization(Request $request, callable $work): Response
    {
        $actor = $request->attributes->get('user_administrator');
        $user = $request->attributes->get('auth_user');
        if (!$actor instanceof UserAdministrator || !$user instanceof User) {
            throw new \LogicException('The user_administration middleware is required.');
        }
        if ($actor->organization() === null) {
            return $this->error('The X-Organization header is required.', 400);
        }
        try {
            return $work($actor, $user);
        } catch (\InvalidArgumentException $e) {
            return $this->invalid($e);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), 403);
        } catch (TooManyInvitationsException $e) {
            $response = $this->error($e->getMessage(), 429);
            $response->headers->set('Retry-After', (string) $e->retryAfter);

            return $response;
        }
    }

    private function invalid(\InvalidArgumentException $e): Response
    {
        return $this->error($e->getMessage(), str_contains($e->getMessage(), 'already exists') ? 409 : 400);
    }

    /** Unknown, used, cancelled, expired or no longer backed by who sent it: always the same. */
    private function unusable(): Response
    {
        return $this->error('This invitation is not valid any more.', 404, 'invitation.unusable');
    }

    private function id(Request $request): string
    {
        return (string) $request->attributes->get('id', '');
    }

    private function token(Request $request): string
    {
        $token = $request->request->all()['token'] ?? null;

        return is_string($token) ? $token : '';
    }

    private function text(Request $request, string $field): string
    {
        $value = $request->request->all()[$field] ?? '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new \InvalidArgumentException(ucfirst($field) . ' must be valid text.');
        }

        return $value;
    }

    private function role(Request $request): string|MembershipRole|null
    {
        $body = $request->request->all();
        $role = $body['role'] ?? null;
        $roleId = $body['role_id'] ?? null;
        if ($role !== null && $roleId !== null) {
            throw new \InvalidArgumentException('Send either role or role_id.');
        }
        if ($role === null && $roleId === null) {
            return null;
        }
        $known = is_string($role) ? MembershipRole::tryFrom($role) : $roleId;

        return $known instanceof MembershipRole || (is_string($known) && mb_check_encoding($known, 'UTF-8'))
            ? $known
            : throw new \InvalidArgumentException('Unknown organization role.');
    }
}
