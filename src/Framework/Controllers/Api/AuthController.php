<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers\Api;

use Doctrine\DBAL\Exception\RetryableException;
use Libok\Application\UseCases\Auth\EmailNotConfirmedException;
use Libok\Application\UseCases\Auth\LoginUseCase;
use Libok\Application\UseCases\Auth\LogoutUseCase;
use Libok\Application\UseCases\Auth\RefreshTokenUseCase;
use Libok\Application\UseCases\Auth\SessionRenewedElsewhereException;
use Libok\Application\UseCases\Auth\SessionService;
use Libok\Application\UseCases\Auth\SessionTokenReusedException;
use Libok\Application\UseCases\Auth\SignInGuard;
use Libok\Application\UseCases\Auth\SignInPausedException;
use Libok\Application\UseCases\RegisterUserUseCase;
use Libok\Application\UseCases\TwoFactor\ChallengeExpiredException;
use Libok\Application\UseCases\TwoFactor\TwoFactorCheck;
use Libok\Application\UseCases\TwoFactor\TwoFactorPausedException;
use Libok\Application\UseCases\TwoFactor\TwoFactorRequiredException;
use Libok\Application\UseCases\TwoFactor\TwoFactorSignIn;
use Libok\Application\UseCases\TwoFactor\TwoFactorUnavailableException;
use Libok\Application\UseCases\TwoFactor\WrongCodeException;
use Libok\Domain\Entities\User;
use Libok\Domain\Repositories\UserRepositoryInterface;
use Libok\Framework\Controllers\BaseController;
use Libok\Framework\Middleware\TransactionMiddleware;
use Libok\Framework\Resources\UserResource;
use Libok\Infrastructure\Services\JwtService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends BaseController
{
    private bool $isProduction;

    public function __construct(
        private readonly LoginUseCase $loginUseCase,
        private readonly RegisterUserUseCase $registerUserUseCase,
        private readonly RefreshTokenUseCase $refreshTokenUseCase,
        private readonly LogoutUseCase $logoutUseCase,
        private readonly UserRepositoryInterface $userRepository,
        private readonly JwtService $jwtService,
        private readonly SessionService $sessions,
        private readonly SignInGuard $signIn,
        private readonly TwoFactorCheck $twoFactorCheck,
    ) {
        $this->isProduction = (($_ENV['APP_ENV'] ?? 'production') === 'production');
    }

    public function register(Request $request): Response
    {
        try {
            $user = $this->registerUserUseCase->execute(
                (string) $request->request->get('name', ''),
                (string) $request->request->get('email', ''),
                (string) $request->request->get('password', ''),
            );

            return $this->json(UserResource::toArray($user), 201, 'Registration successful. Confirm your email to sign in.');
        } catch (\InvalidArgumentException $e) {
            $status = str_contains($e->getMessage(), 'already exists') ? 409 : 400;

            return $this->error($e->getMessage(), $status);
        }
    }

    public function login(Request $request): Response
    {
        try {
            $result = $this->loginUseCase->execute(
                $request->request->all(),
                $request->getClientIp(),
                (string) $request->headers->get('User-Agent', ''),
            );

            return $this->signedIn($result);
        } catch (TwoFactorRequiredException $e) {
            $response = $this->error($e->getMessage(), 401, 'auth.two_factor_required');
            $response->headers->set('Set-Cookie', $this->buildCookieHeader('two_factor', $e->challenge, '/api', TwoFactorSignIn::SECONDS), false);

            return $response;
        } catch (SignInPausedException $e) {
            if ($e->justStarted) {
                $email = (string) $request->request->get('email', '');
                $ip = $request->getClientIp() ?? 'unknown';
                $userAgent = (string) $request->headers->get('User-Agent', '');
                $request->attributes->set(
                    TransactionMiddleware::AFTER_REFUSAL,
                    fn () => $this->signIn->record($email, $ip, $userAgent),
                );
            }
            $response = $this->error($e->getMessage(), 429, 'auth.sign_in_paused');
            $response->headers->set('Retry-After', (string) $e->retryAfter);

            return $response;
        } catch (EmailNotConfirmedException $e) {
            return $this->error($e->getMessage(), 403, 'auth.email_not_confirmed');
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 401, 'auth.invalid_credentials');
        }
    }

    /**
     * The second step of a sign-in, within five minutes of the first.
     */
    public function twoFactor(Request $request): Response
    {
        $code = $request->request->all()['two_factor_code'] ?? null;
        if (!is_string($code) || $code === '') {
            return $this->error('The code is required.', 400);
        }
        $challenge = $request->cookies->all()['two_factor'] ?? '';
        $ip = $request->getClientIp();
        $userAgent = (string) $request->headers->get('User-Agent', '');
        try {
            $result = $this->loginUseCase->complete(is_string($challenge) ? $challenge : '', $code, $ip, $userAgent);
            $request->attributes->set('audit_action', 'api.auth.two_factor');
            $request->attributes->set('auth_user_id', $result['user']['id']);
            $response = $this->signedIn($result);
            $this->clearTwoFactorCookie($response);

            return $response;
        } catch (ChallengeExpiredException $e) {
            $response = $this->error($e->getMessage(), 401, 'auth.two_factor_expired');
            $this->clearTwoFactorCookie($response);

            return $response;
        } catch (WrongCodeException $e) {
            return $this->error($e->getMessage(), 401, 'auth.wrong_two_factor_code');
        } catch (TwoFactorUnavailableException $e) {
            return $this->error($e->getMessage(), 503, 'auth.two_factor_unavailable');
        } catch (TwoFactorPausedException $e) {
            if ($e->justStarted) {
                $request->attributes->set(
                    TransactionMiddleware::AFTER_REFUSAL,
                    fn () => $this->twoFactorCheck->recordPause($e->userId, $ip ?? 'unknown', $userAgent),
                );
            }
            $response = $this->error($e->getMessage(), 429, 'auth.two_factor_paused');
            $response->headers->set('Retry-After', (string) $e->retryAfter);

            return $response;
        }
    }

    public function refresh(Request $request): Response
    {
        try {
            $rawToken = (string) $request->cookies->get('refresh_token', '');
            if ($rawToken === '') {
                return $this->error('Authentication required.', 401);
            }

            $result = $this->refreshTokenUseCase->execute($rawToken);
            $payload = $this->jwtService->decode($result['access_token']);
            $userId = $payload['sub'] ?? null;
            $user = is_string($userId) ? $this->userRepository->findById($userId) : null;

            $response = $this->json(
                ['user' => $user instanceof User ? UserResource::toArray($user) : null],
                200,
                'Session refreshed.',
            );
            $this->setAccessTokenCookie($response, $result['access_token']);
            $this->setRefreshTokenCookie($response, $result['refresh_token']);

            return $response;
        } catch (SessionRenewedElsewhereException $e) {
            // The cookies are kept: the other request just set new ones.
            return $this->error($e->getMessage(), 409, 'auth.session_just_renewed');
        } catch (\Throwable $e) {
            if ($e instanceof RetryableException) {
                throw $e;
            }
            if ($e instanceof SessionTokenReusedException) {
                $ip = $request->getClientIp() ?? 'unknown';
                $userAgent = (string) $request->headers->get('User-Agent', '');
                $request->attributes->set(
                    TransactionMiddleware::AFTER_REFUSAL,
                    fn () => $this->sessions->endStolen($e->sessionId, $e->userId, $ip, $userAgent),
                );
            }
            $response = $this->error('Authentication required.', 401);
            $this->clearAccessTokenCookie($response);
            $this->clearRefreshTokenCookie($response);

            return $response;
        }
    }

    public function logout(Request $request): Response
    {
        // Not hidden: an answer "signed out" while the session goes on would be wrong.
        $rawToken = (string) $request->cookies->get('refresh_token', '');
        if ($rawToken !== '') {
            $this->logoutUseCase->execute($rawToken);
        }

        $response = $this->json(null, 200, 'Logout successful.');
        $this->clearAccessTokenCookie($response);
        $this->clearRefreshTokenCookie($response);

        return $response;
    }

    public function me(Request $request): Response
    {
        $user = $request->attributes->get('auth_user');
        if (!$user instanceof User) {
            return $this->error('Authentication required.', 401);
        }

        return $this->json(UserResource::toArray($user));
    }

    public function ping(Request $request): Response
    {
        $roles = $request->attributes->get('auth_roles', []);
        if (!is_array($roles)) {
            $roles = [];
        }

        /** @var list<string> $roleNames */
        $roleNames = array_values(array_filter($roles, 'is_string'));

        return $this->json(['ok' => true, 'roles' => $roleNames]);
    }

    /**
     * @param array{access_token: string, refresh_token: string, user: array<string, mixed>} $result
     */
    private function signedIn(array $result): Response
    {
        $response = $this->json(['user' => $result['user']], 200, 'Login successful.');
        $this->setAccessTokenCookie($response, $result['access_token']);
        $this->setRefreshTokenCookie($response, $result['refresh_token']);

        return $response;
    }

    private function setAccessTokenCookie(Response $response, string $token): void
    {
        $ttl = (int) ($_ENV['JWT_ACCESS_TTL'] ?? 900);
        $response->headers->set('Set-Cookie', $this->buildCookieHeader('access_token', $token, '/', $ttl), false);
    }

    private function setRefreshTokenCookie(Response $response, string $token): void
    {
        $ttl = (int) ($_ENV['JWT_REFRESH_TTL'] ?? 1209600);
        $response->headers->set('Set-Cookie', $this->buildCookieHeader('refresh_token', $token, '/api', $ttl), false);
    }

    private function clearAccessTokenCookie(Response $response): void
    {
        $response->headers->set(
            'Set-Cookie',
            $this->buildCookieHeader('access_token', '', '/', 0) . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT',
            false
        );
    }

    private function clearRefreshTokenCookie(Response $response): void
    {
        $response->headers->set(
            'Set-Cookie',
            $this->buildCookieHeader('refresh_token', '', '/api', 0) . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT',
            false
        );
    }

    private function clearTwoFactorCookie(Response $response): void
    {
        $response->headers->set(
            'Set-Cookie',
            $this->buildCookieHeader('two_factor', '', '/api', 0) . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT',
            false
        );
    }

    private function buildCookieHeader(string $name, string $value, string $path, int $maxAge): string
    {
        $secure = $this->isProduction ? '; Secure' : '';
        $domain = trim((string) ($_ENV['COOKIE_DOMAIN'] ?? ''));
        $domainPart = $domain !== '' ? '; Domain=' . $domain : '';
        $sameSite = trim((string) ($_ENV['COOKIE_SAMESITE'] ?? 'Lax'));
        if (!in_array($sameSite, ['Lax', 'Strict', 'None'], true)) {
            $sameSite = 'Lax';
        }
        if ($sameSite === 'None' && !$this->isProduction) {
            $sameSite = 'Lax';
        }

        return sprintf(
            '%s=%s; Path=%s; HttpOnly; SameSite=%s%s%s; Max-Age=%d',
            $name,
            rawurlencode($value),
            $path,
            $sameSite,
            $secure,
            $domainPart,
            $maxAge
        );
    }
}
