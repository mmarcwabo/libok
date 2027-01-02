<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers\Api;

use Libok\Application\UseCases\Account\OwnPasswordRequiredException;
use Libok\Application\UseCases\Account\TooManyAttemptsException;
use Libok\Application\UseCases\Account\WrongPasswordException;
use Libok\Application\UseCases\TwoFactor\SetUpTwoFactorUseCase;
use Libok\Application\UseCases\TwoFactor\TwoFactorCheck;
use Libok\Application\UseCases\TwoFactor\TwoFactorPausedException;
use Libok\Application\UseCases\TwoFactor\TwoFactorUnavailableException;
use Libok\Application\UseCases\TwoFactor\WrongCodeException;
use Libok\Domain\Repositories\TwoFactorRepositoryInterface;
use Libok\Framework\Controllers\BaseController;
use Libok\Framework\Middleware\TransactionMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two-factor sign-in of one's own account.
 */
final class TwoFactorController extends BaseController
{
    use ReadsOwnAccount;

    public function __construct(
        private readonly SetUpTwoFactorUseCase $setUp,
        private readonly TwoFactorCheck $check,
        private readonly TwoFactorRepositoryInterface $repository,
    ) {
    }

    public function show(Request $request): Response
    {
        $twoFactor = $this->repository->find($this->userId($request));
        $isOn = $twoFactor?->isActive() === true;

        return $this->json([
            'enabled' => $isOn,
            'enabled_at' => $twoFactor?->getConfirmedAt()?->format(\DateTimeInterface::ATOM),
            'recovery_codes_left' => $isOn ? $twoFactor->countRecoveryCodes() : 0,
        ]);
    }

    public function start(Request $request): Response
    {
        return $this->answer($request, function () use ($request): Response {
            $started = $this->setUp->start($this->userId($request), $this->text($request, 'current_password'));
            $this->audit($request, 'api.account.two_factor_started', $this->userId($request));

            return $this->json($started, 200, 'Scan the code with an authenticator app, then confirm with the code it shows.');
        });
    }

    public function confirm(Request $request): Response
    {
        return $this->answer($request, function () use ($request): Response {
            $codes = $this->setUp->confirm($this->userId($request), $this->sessionId($request), $this->text($request, 'two_factor_code'));
            $this->audit($request, 'api.account.two_factor_on', $this->userId($request));

            return $this->json(['recovery_codes' => $codes], 200, 'Two-factor sign-in is on. Keep the recovery codes: they are not shown again.');
        });
    }

    public function turnOff(Request $request): Response
    {
        return $this->answer($request, function () use ($request): Response {
            $this->setUp->turnOff(
                $this->userId($request),
                $this->sessionId($request),
                $this->text($request, 'current_password'),
                $this->text($request, 'two_factor_code'),
            );
            $this->audit($request, 'api.account.two_factor_off', $this->userId($request));

            return $this->json(null, 200, 'Two-factor sign-in is off.');
        });
    }

    public function renewRecoveryCodes(Request $request): Response
    {
        return $this->answer($request, function () use ($request): Response {
            $codes = $this->setUp->renewRecoveryCodes(
                $this->userId($request),
                $this->text($request, 'current_password'),
                $this->text($request, 'two_factor_code'),
            );
            $this->audit($request, 'api.account.recovery_codes_renewed', $this->userId($request));

            return $this->json(['recovery_codes' => $codes], 200, 'The codes before do not work any more.');
        });
    }

    /**
     * @param callable(): Response $work
     */
    private function answer(Request $request, callable $work): Response
    {
        try {
            return $work();
        } catch (WrongPasswordException $e) {
            return $this->error($e->getMessage(), 403, 'account.wrong_password');
        } catch (OwnPasswordRequiredException $e) {
            return $this->error($e->getMessage(), 403, 'account.own_password_required');
        } catch (WrongCodeException $e) {
            return $this->error($e->getMessage(), 403, 'account.wrong_two_factor_code');
        } catch (TwoFactorUnavailableException $e) {
            return $this->error($e->getMessage(), 503, 'auth.two_factor_unavailable');
        } catch (TwoFactorPausedException | TooManyAttemptsException $e) {
            if ($e instanceof TwoFactorPausedException && $e->justStarted) {
                $ip = $request->getClientIp() ?? 'unknown';
                $userAgent = (string) $request->headers->get('User-Agent', '');
                $request->attributes->set(
                    TransactionMiddleware::AFTER_REFUSAL,
                    fn () => $this->check->recordPause($e->userId, $ip, $userAgent),
                );
            }
            $response = $this->error($e->getMessage(), 429, $e instanceof TwoFactorPausedException ? 'auth.two_factor_paused' : '');
            $response->headers->set('Retry-After', (string) $e->retryAfter);

            return $response;
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 400);
        }
    }
}
