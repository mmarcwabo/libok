<?php

declare(strict_types=1);

namespace Tests\Infrastructure\Services;

use Libok\Infrastructure\Services\TotpService;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TotpServiceTest extends TestCase
{
    /** '12345678901234567890', the secret of the examples in RFC 6238. */
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    #[TestWith([59, '287082'])]
    #[TestWith([1111111109, '081804'])]
    #[TestWith([1234567890, '005924'])]
    #[TestWith([2000000000, '279037'])]
    #[TestWith([20000000000, '353130'])]
    public function testCodesAreThoseOfTheStandard(int $time, string $code): void
    {
        self::assertSame($code, (new TotpService())->codeAt(self::SECRET, $time));
    }

    public function testACodeWorksAroundItsTimeAndOnlyOnce(): void
    {
        $totp = new TotpService();
        $now = time();
        $counter = $totp->verify(self::SECRET, $totp->codeAt(self::SECRET, $now), null);
        self::assertNotNull($counter);
        self::assertNull($totp->verify(self::SECRET, $totp->codeAt(self::SECRET, $now), $counter), 'Used.');
        self::assertNull($totp->verify(self::SECRET, $totp->codeAt(self::SECRET, $now - 30), $counter), 'Older than the one used.');
        self::assertSame($counter + 1, $totp->verify(self::SECRET, $totp->codeAt(self::SECRET, $now + 30), $counter));
        self::assertNull($totp->verify(self::SECRET, $totp->codeAt(self::SECRET, $now - 90), null));
        self::assertNull($totp->verify(self::SECRET, $totp->codeAt(self::SECRET, $now + 90), null));
    }

    public function testSecretsDifferAndTheAddressNamesTheAccount(): void
    {
        $totp = new TotpService();
        $secret = $totp->generateSecret();
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        self::assertNotSame($secret, $totp->generateSecret());
        self::assertSame(
            "otpauth://totp/My%20ERP:ada%2Bx%40example.test?secret={$secret}&issuer=My%20ERP&algorithm=SHA1&digits=6&period=30",
            $totp->uri($secret, 'ada+x@example.test', 'My ERP'),
        );
    }
}
