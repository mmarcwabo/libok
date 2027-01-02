<?php

declare(strict_types=1);

namespace Tests\Infrastructure\Services;

use Libok\Infrastructure\Services\SecretCipher;
use Libok\Infrastructure\Services\SecretUnreadableException;
use PHPUnit\Framework\TestCase;

final class SecretCipherTest extends TestCase
{
    private const OLD = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';
    private const NEW = 'ff0102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    public function testASecretIsReadAgainOnlyForItsOwner(): void
    {
        $cipher = new SecretCipher(self::OLD);
        $stored = $cipher->encrypt('secret', 'ada');
        self::assertStringNotContainsString('secret', $stored);
        self::assertNotSame($stored, $cipher->encrypt('secret', 'ada'));
        self::assertSame('secret', $cipher->decrypt($stored, 'ada'));
        $this->assertUnreadable($cipher, $stored, 'bob');
    }

    public function testADamagedSecretIsRefused(): void
    {
        $cipher = new SecretCipher(self::OLD);
        [$version, $key, $value] = explode(':', $cipher->encrypt('secret', 'ada'));
        $raw = (string) base64_decode($value, true);
        $raw[28] = chr(ord($raw[28]) ^ 1);
        foreach (['', 'x', "{$version}:{$key}:", "v2:{$key}:{$value}", "{$version}:{$key}:" . base64_encode($raw)] as $stored) {
            $this->assertUnreadable($cipher, $stored, 'ada');
        }
    }

    public function testAKeyCanBeReplaced(): void
    {
        $stored = (new SecretCipher(self::OLD))->encrypt('secret', 'ada');
        $cipher = new SecretCipher(self::NEW, [self::OLD]);
        self::assertSame('secret', $cipher->decrypt($stored, 'ada'));
        self::assertFalse($cipher->usesCurrentKey($stored));
        self::assertTrue($cipher->usesCurrentKey($cipher->encrypt('secret', 'ada')));
        $this->assertUnreadable(new SecretCipher(self::NEW), $stored, 'ada');
    }

    public function testWithoutAKeyNothingIsEncryptedAndAMalformedKeyCountsAsMissing(): void
    {
        self::assertFalse((new SecretCipher(''))->isConfigured());
        self::assertFalse((new SecretCipher(''))->hasMalformedKey());
        foreach (['short', str_repeat('g', 64)] as $key) {
            $cipher = new SecretCipher($key, [self::OLD]);
            self::assertSame([false, true], [$cipher->isConfigured(), $cipher->hasMalformedKey()]);
            self::assertSame('secret', $cipher->decrypt((new SecretCipher(self::OLD))->encrypt('secret', 'ada'), 'ada'));
            self::assertTrue((new SecretCipher(self::OLD, [$key]))->hasMalformedKey());
        }
        $this->expectException(SecretUnreadableException::class);
        (new SecretCipher(''))->encrypt('secret', 'ada');
    }

    private function assertUnreadable(SecretCipher $cipher, string $stored, string $context): void
    {
        try {
            $cipher->decrypt($stored, $context);
            self::fail('Read: ' . $stored);
        } catch (SecretUnreadableException $error) {
            self::assertStringNotContainsString(self::OLD, $error->getMessage());
        }
    }
}
