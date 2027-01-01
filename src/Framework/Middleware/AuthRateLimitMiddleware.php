<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Libok\Application\Contracts\RateLimiterInterface;

/**
 * An office often shares one address. SignInGuard limits the tries for one account.
 */
final class AuthRateLimitMiddleware extends RateLimitMiddleware
{
    public function __construct(RateLimiterInterface $limiter)
    {
        parent::__construct($limiter, 20, 900);
    }
}
