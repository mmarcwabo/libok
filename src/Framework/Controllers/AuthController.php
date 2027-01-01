<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers;

use Doctrine\ORM\EntityManagerInterface;
use Libok\Application\UseCases\Auth\SessionService;
use Libok\Application\UseCases\Auth\SignInGuard;
use Libok\Application\UseCases\Auth\SignInPausedException;
use Libok\Application\UseCases\LoginUserUseCase;
use Libok\Application\UseCases\RegisterUserUseCase;
use Libok\Domain\Entities\UserSession;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends BaseController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LoginUserUseCase $loginUser,
        private readonly RegisterUserUseCase $registerUser,
        private readonly SessionService $sessions,
        private readonly SignInGuard $signIn,
    ) {
    }

    public function showLoginForm(Request $request): Response
    {
        return $this->render('auth/login');
    }

    public function login(Request $request): Response
    {
        $email = (string) $request->request->get('email', '');
        $password = (string) $request->request->get('password', '');

        // The same sessions as the API: a password reset ends this one too.
        $open = function () use ($request, $email, $password): ?UserSession {
            $user = $this->loginUser->execute($email, $password);

            return $user === null || $user->isEmailConfirmationPending()
                ? null
                : $this->sessions->open($user, $request->getClientIp(), (string) $request->headers->get('User-Agent', ''));
        };
        try {
            $session = $this->entityManager->getConnection()->transactional($open);
        } catch (SignInPausedException $e) {
            if ($e->justStarted) {
                $this->entityManager->getConnection()->transactional(fn () => $this->signIn->record(
                    $email,
                    $request->getClientIp() ?? 'unknown',
                    (string) $request->headers->get('User-Agent', ''),
                ));
            }
            $response = $this->render('auth/login', ['error' => $e->getMessage()])->setStatusCode(429);
            $response->headers->set('Retry-After', (string) $e->retryAfter);

            return $response;
        }
        if ($session !== null) {
            // Someone else may know the id used before.
            session_regenerate_id(true);
            $_SESSION['user_id'] = $session->getUser()->getId();
            $_SESSION['user_name'] = $session->getUser()->getName();
            $_SESSION['session_id'] = $session->getId();

            return new RedirectResponse('/users');
        }

        return $this->render('auth/login', ['error' => 'Invalid credentials, or email not confirmed yet']);
    }

    public function showRegistrationForm(Request $request): Response
    {
        return $this->render('auth/register');
    }

    public function register(Request $request): Response
    {
        $name = (string) $request->request->get('name', '');
        $email = (string) $request->request->get('email', '');
        $password = (string) $request->request->get('password', '');

        try {
            $this->registerUser->execute($name, $email, $password);

            return new RedirectResponse('/login');
        } catch (\InvalidArgumentException $e) {
            return $this->render('auth/register', ['error' => $e->getMessage()]);
        }
    }

    public function logout(Request $request): Response
    {
        $sessionId = $_SESSION['session_id'] ?? null;
        $userId = $_SESSION['user_id'] ?? null;
        if (is_string($sessionId) && is_string($userId)) {
            $this->entityManager->getConnection()->transactional(fn (): bool => $this->sessions->end($sessionId, $userId));
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        return new RedirectResponse('/login');
    }
}
