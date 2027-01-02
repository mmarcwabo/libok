<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Services;

/**
 * Codes of an authenticator app: RFC 6238 with SHA-1, 6 digits and 30 seconds, which every
 * app supports. The code before and the one after are accepted, for clocks that differ.
 */
final class TotpService
{
    private const PERIOD = 30;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(): string
    {
        $secret = '';
        for ($i = 0; $i < 32; ++$i) {
            $secret .= self::ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    /** What the QR code contains. */
    public function uri(#[\SensitiveParameter] string $secret, string $account, string $issuer): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=%d',
            rawurlencode($issuer),
            rawurlencode($account),
            $secret,
            rawurlencode($issuer),
            self::PERIOD,
        );
    }

    public function codeAt(#[\SensitiveParameter] string $secret, int $timestamp): string
    {
        return $this->code($this->decode($secret), intdiv($timestamp, self::PERIOD));
    }

    /**
     * @param int|null $lastCounter the one returned for the last code used: it and earlier ones are refused
     * @return int|null null if the code is wrong or was used
     */
    public function verify(#[\SensitiveParameter] string $secret, string $code, ?int $lastCounter): ?int
    {
        $key = $this->decode($secret);
        $now = intdiv(time(), self::PERIOD);
        foreach ([$now - 1, $now, $now + 1] as $counter) {
            if (($lastCounter === null || $counter > $lastCounter) && hash_equals($this->code($key, $counter), $code)) {
                return $counter;
            }
        }

        return null;
    }

    private function code(#[\SensitiveParameter] string $key, int $counter): string
    {
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
        /** @var array{1: int} $part */
        $part = unpack('N', $hash, ord($hash[19]) & 0x0F);

        return str_pad((string) (($part[1] & 0x7FFFFFFF) % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** Base32. */
    private function decode(#[\SensitiveParameter] string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $character) {
            $value = strpos(self::ALPHABET, $character);
            if ($value === false) {
                throw new \InvalidArgumentException('Invalid authenticator secret.');
            }
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $byte) {
            $bytes .= chr((int) bindec($byte));
        }

        return $bytes;
    }
}
