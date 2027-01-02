<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Services;

/**
 * Encrypts secrets that the application must be able to read again (AES-256-GCM).
 *
 * Each one is tied to its owner with $context, so a value copied to another row is refused.
 * It also names its key. To replace the key, move the old one to APP_ENCRYPTION_KEY_PREVIOUS
 * and run `bin/libok secrets:reencrypt`.
 */
final class SecretCipher
{
    private const VERSION = 'v1';
    private const ALGORITHM = 'aes-256-gcm';

    private readonly ?string $current;

    /** @var array<string, string> key id => key */
    private readonly array $keys;

    private readonly bool $hasMalformedKey;

    /**
     * A malformed key counts as missing. It must not stop people who do not need it.
     *
     * @param string $key 64 hexadecimal characters, or empty: then nothing can be encrypted
     * @param list<string> $previous
     */
    public function __construct(#[\SensitiveParameter] string $key, #[\SensitiveParameter] array $previous = [])
    {
        $keys = [];
        $given = array_filter([$key, ...$previous], static fn (string $one): bool => $one !== '');
        $usable = array_filter($given, self::isWellFormed(...));
        foreach ($usable as $one) {
            $binary = (string) hex2bin($one);
            $keys[self::idOf($binary)] = $binary;
        }
        $this->current = self::isWellFormed($key) ? self::idOf((string) hex2bin($key)) : null;
        $this->keys = $keys;
        $this->hasMalformedKey = count($usable) < count($given);
    }

    public static function fromEnvironment(): self
    {
        $previous = array_map('trim', explode(',', (string) ($_ENV['APP_ENCRYPTION_KEY_PREVIOUS'] ?? '')));

        return new self(trim((string) ($_ENV['APP_ENCRYPTION_KEY'] ?? '')), $previous);
    }

    public function isConfigured(): bool
    {
        return $this->current !== null;
    }

    public function hasMalformedKey(): bool
    {
        return $this->hasMalformedKey;
    }

    public function encrypt(#[\SensitiveParameter] string $plain, string $context): string
    {
        if ($this->current === null) {
            throw new SecretUnreadableException('APP_ENCRYPTION_KEY is missing or malformed.');
        }
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::ALGORITHM, $this->keys[$this->current], OPENSSL_RAW_DATA, $nonce, $tag, $context);
        if ($cipher === false) {
            throw new \RuntimeException('The secret could not be encrypted.');
        }

        return implode(':', [self::VERSION, $this->current, base64_encode($nonce . $tag . $cipher)]);
    }

    /**
     * @throws SecretUnreadableException
     */
    public function decrypt(string $stored, string $context): string
    {
        [$version, $id, $encoded] = explode(':', $stored, 3) + ['', '', ''];
        $raw = (string) base64_decode($encoded, true);
        if ($version !== self::VERSION || strlen($raw) < 28) {
            throw new SecretUnreadableException('The stored secret is damaged.');
        }
        if (!isset($this->keys[$id])) {
            throw new SecretUnreadableException('The key of a stored secret is missing or malformed in APP_ENCRYPTION_KEY and APP_ENCRYPTION_KEY_PREVIOUS.');
        }
        $plain = openssl_decrypt(substr($raw, 28), self::ALGORITHM, $this->keys[$id], OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $context);
        if ($plain === false) {
            throw new SecretUnreadableException('The stored secret is damaged, or belongs to something else.');
        }

        return $plain;
    }

    public function usesCurrentKey(string $stored): bool
    {
        return $this->current !== null && str_starts_with($stored, self::VERSION . ':' . $this->current . ':');
    }

    private static function isWellFormed(#[\SensitiveParameter] string $key): bool
    {
        return strlen($key) === 64 && ctype_xdigit($key);
    }

    private static function idOf(#[\SensitiveParameter] string $key): string
    {
        return substr(hash_hmac('sha256', 'libok key id', $key), 0, 12);
    }
}
