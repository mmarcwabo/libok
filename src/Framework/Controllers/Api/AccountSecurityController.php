<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers\Api;

use Libok\Application\UseCases\Account\ChangeEmailUseCase;
use Libok\Application\UseCases\Account\ChangePasswordUseCase;
use Libok\Application\UseCases\Account\ConfirmEmailUseCase;
use Libok\Application\UseCases\Account\OwnPasswordRequiredException;
use Libok\Application\UseCases\Account\RequestAccountLinkUseCase;
use Libok\Application\UseCases\Account\ResetPasswordUseCase;
use Libok\Application\UseCases\Account\TooManyAttemptsException;
use Libok\Application\UseCases\Account\WrongPasswordException;
use Libok\Application\UseCases\Auth\SessionService;
use Libok\Domain\Entities\User;
use Libok\Domain\Entities\UserSession;
use Libok\Domain\Enums\AccountTokenPurpose;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Domain\Repositories\UserSessionRepositoryInterface;
use Libok\Framework\Controllers\BaseController;
use Libok\Framework\Resources\SessionResource;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Password, email and sessions of one's own account.
 */
final class AccountSecurityController extends BaseController
{
    use ReadsOwnAccount;

    public function __construct(
        private readonly RequestAccountLinkUseCase $requestLink,
        private readonly ResetPasswordUseCase $resetPassword,
        private readonly ConfirmEmailUseCase $confirmEmail,
        private readonly ChangePasswordUseCase $changePassword,
        private readonly ChangeEmailUseCase $changeEmail,
        private readonly UserSessionRepositoryInterface $sessions,
        private readonly UserRepositoryInterface $users,
        private readonly SessionService $sessionService,
    ) {
    }

    public function forgotPassword(Request $request): Response
    {
        return $this->sendLink($request, AccountTokenPurpose::PASSWORD_RESET, 'api.account.password_forgotten');
    }

    public function resendConfirmation(Request $request): Response
    {
        return $this->sendLink($request, AccountTokenPurpose::EMAIL_CONFIRMATION, 'api.account.confirmation_requested');
    }

    public function resetPassword(Request $request): Response
    {
        return $this->answer(fn (): Response => $this->afterLink(
            $request,
            $this->resetPassword->execute($this->text($request, 'token'), $this->text($request, 'password')),
            'api.account.password_reset',
            'Password changed. Sign in with the new one.',
        ));
    }

    public function confirmEmail(Request $request): Response
    {
        return $this->answer(fn (): Response => $this->afterLink(
            $request,
            $this->confirmEmail->execute($this->text($request, 'token')),
            'api.account.email_confirmed',
            'Email confirmed. You can sign in.',
        ));
    }

    public function changePassword(Request $request): Response
    {
        return $this->answer(function () use ($request): Response {
            $this->changePassword->execute(
                $this->userId($request),
                $this->sessionId($request),
                $this->text($request, 'current_password'),
                $this->text($request, 'password'),
            );
            $this->audit($request, 'api.account.password_changed', $this->userId($request));

            return $this->json(null, 200, 'Password changed. Other sessions are ended.');
        });
    }

    public function changeEmail(Request $request): Response
    {
        return $this->answer(function () use ($request): Response {
            $this->changeEmail->request(
                $this->userId($request),
                $this->text($request, 'current_password'),
                $this->text($request, 'email'),
            );
            $this->audit($request, 'api.account.email_change_requested', $this->userId($request));

            return $this->json(null, 202, 'Open the link sent to the new address.');
        });
    }

    public function confirmNewEmail(Request $request): Response
    {
        return $this->answer(function () use ($request): Response {
            if (!$this->changeEmail->confirm($this->userId($request), $this->text($request, 'token'))) {
                return $this->unusable();
            }
            $this->audit($request, 'api.account.email_changed', $this->userId($request));

            return $this->json(null, 200, 'Email changed.');
        });
    }

    public function sessions(Request $request): Response
    {
        return $this->json(array_map(
            fn (UserSession $session): array => SessionResource::toArray($session, $this->sessionId($request)),
            $this->sessions->findAllActive($this->userId($request)),
        ));
    }

    public function endSession(Request $request): Response
    {
        $id = (string) $request->attributes->get('id', '');
        if (!Uuid::isValid($id) || !$this->sessionService->end(strtolower($id), $this->userId($request))) {
            return $this->error('Resource not found.', 404);
        }
        $this->audit($request, 'api.account.session_ended', strtolower($id));

        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    public function endOtherSessions(Request $request): Response
    {
        $userId = $this->userId($request);
        $this->users->findForUpdate($userId);
        $this->sessions->endAll($userId, $this->sessionId($request));
        $this->audit($request, 'api.account.other_sessions_ended', $userId);

        return new Response('', 204, ['Cache-Control' => 'no-store']);
    }

    private function sendLink(Request $request, AccountTokenPurpose $purpose, string $action): Response
    {
        return $this->answer(function () use ($request, $purpose, $action): Response {
            $this->requestLink->execute($purpose, $this->text($request, 'email'));
            $this->audit($request, $action);

            return $this->json(null, 202, 'If an account can use it, a link was sent to this address.');
        });
    }

    private function afterLink(Request $request, ?User $user, string $action, string $message): Response
    {
        if ($user === null) {
            return $this->unusable();
        }
        $request->attributes->set('auth_user_id', $user->getId());
        $this->audit($request, $action, $user->getId());

        return $this->json(null, 200, $message);
    }

    /**
     * @param callable(): Response $work
     */
    private function answer(callable $work): Response
    {
        try {
            return $work();
        } catch (WrongPasswordException $e) {
            return $this->error($e->getMessage(), 403, 'account.wrong_password');
        } catch (OwnPasswordRequiredException $e) {
            return $this->error($e->getMessage(), 403, 'account.own_password_required');
        } catch (TooManyAttemptsException $e) {
            $response = $this->error($e->getMessage(), 429);
            $response->headers->set('Retry-After', (string) $e->retryAfter);

            return $response;
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), str_contains($e->getMessage(), 'already exists') ? 409 : 400);
        }
    }

    /** Unknown, used, replaced, expired or of another account: always the same. */
    private function unusable(): Response
    {
        return $this->error('This link is not valid any more.', 404, 'account.link_unusable');
    }
}
