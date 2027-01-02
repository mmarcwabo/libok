<?php

declare(strict_types=1);

namespace Libok\Framework\Middleware;

use Libok\Domain\Entities\Organization;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who must have used a second factor. They can still sign in, to set it up.
 */
final class TwoFactorPolicy
{
    /** A value that means neither yes nor no was meant to protect something. */
    public static function platformRequires(): bool
    {
        return filter_var($_ENV['PLATFORM_TWO_FACTOR_REQUIRED'] ?? '', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /** @return Response|null null if the session may act in the organization */
    public static function refuseOrganization(Request $request, Organization $organization): ?Response
    {
        return $organization->requiresTwoFactor() && !self::wasUsed($request)
            ? self::refusal('This organization requires two-factor sign-in. Set it up for your account.', 'organization.two_factor_required')
            : null;
    }

    /** @return Response|null null if the session may act as a platform administrator */
    public static function refusePlatform(Request $request): ?Response
    {
        return self::platformRequires() && !self::wasUsed($request)
            ? self::refusal('Platform administrators need two-factor sign-in. Set it up for your account.', 'platform.two_factor_required')
            : null;
    }

    private static function wasUsed(Request $request): bool
    {
        return $request->attributes->get('auth_two_factor') === true;
    }

    private static function refusal(string $message, string $code): Response
    {
        return new Response(
            json_encode(['success' => false, 'message' => $message, 'code' => $code], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            403,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
        );
    }
}
