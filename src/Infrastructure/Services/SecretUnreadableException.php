<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Services;

/**
 * The key is missing or changed, or the stored value was damaged.
 */
final class SecretUnreadableException extends \RuntimeException
{
}
