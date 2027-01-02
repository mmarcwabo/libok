<?php

declare(strict_types=1);

namespace Libok\Framework\Controllers\Api;

use Symfony\Component\HttpFoundation\Request;

/**
 * For controllers that act on the account of the caller.
 */
trait ReadsOwnAccount
{
    private function audit(Request $request, string $action, ?string $objectId = null): void
    {
        $request->attributes->set('audit_action', $action);
        $request->attributes->set('audit_object_id', $objectId);
    }

    private function userId(Request $request): string
    {
        return $this->attribute($request, 'auth_user_id');
    }

    private function sessionId(Request $request): string
    {
        return $this->attribute($request, 'auth_session_id');
    }

    private function attribute(Request $request, string $name): string
    {
        $value = $request->attributes->get($name);

        return is_string($value) ? $value : throw new \LogicException('The auth middleware is required.');
    }

    private function text(Request $request, string $field): string
    {
        $value = $request->request->all()[$field] ?? '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new \InvalidArgumentException(ucfirst(str_replace('_', ' ', $field)) . ' must be valid text.');
        }

        return $value;
    }
}
