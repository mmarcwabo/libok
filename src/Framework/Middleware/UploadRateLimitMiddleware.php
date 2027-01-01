<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Libok\Application\Contracts\RateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * 100 uploads per 15 minutes for each person. Goes after 'auth'.
 */
final class UploadRateLimitMiddleware extends RateLimitMiddleware
{
    public function __construct(RateLimiterInterface $limiter)
    {
        parent::__construct($limiter, 100, 900);
    }

    protected function key(Request $request): string
    {
        $userId = $request->attributes->get('auth_user_id');

        return is_string($userId) ? 'upload:' . $userId : throw new \LogicException('The auth middleware is required.');
    }
}
