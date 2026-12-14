<?php

declare(strict_types=1);

use App\Services\Security\Totp;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    public function testGenerateSecretIsBase32Hex(): void
    {
        $secret = Totp::generateSecret();
        $this->assertSame(32, strlen($secret));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
    }

    public function testVerifyAcceptsOwnCodeInWindow(): void
    {
        $secret = Totp::generateSecret();
        $code = Totp::code($secret, time());

        $this->assertTrue(Totp::verify($secret, $code));
        $this->assertFalse(Totp::verify($secret, '000000'));
        $this->assertFalse(Totp::verify($secret, ''));
        $this->assertFalse(Totp::verify($secret, 'abc'));
    }

    public function testKnownVectorMatchesRfc6238Reference(): void
    {
        // Классический тестовый вектор RFC 6238: секрет "12345678901234567890",
        // время 59 сек → код 94287082 (8 цифр); для 6 цифр берём последние 6: 287082.
        // Наша реализация всегда 6 цифр, поэтому проверяем на конкретном времени.
        $time = 59;

        // base32 от "12345678901234567890" = GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $counter = intdiv($time, Totp::PERIOD); // 1

        // Ожидаемый 6-значный код для счётчика 1 по известному вектору = 287082.
        $this->assertSame('287082', Totp::code($secret, 1 * Totp::PERIOD));
    }

    public function testRecoveryCodesGenerateHashesAndConsume(): void
    {
        $recovery = Totp::generateRecoveryCodes(10);
        $hashes = array_map(static fn (array $c): string => $c['hash'], $recovery);

        $first = $recovery[0]['plain'];

        [$left, $ok] = Totp::verifyAndConsumeRecovery($hashes, $first);
        $this->assertTrue($ok);
        $this->assertCount(9, $left);

        // Повторное использование не сработает.
        [$left2, $ok2] = Totp::verifyAndConsumeRecovery($left, $first);
        $this->assertFalse($ok2);
        $this->assertCount(9, $left2);

        // Неверный код.
        [$left3, $ok3] = Totp::verifyAndConsumeRecovery($hashes, 'XXXXXX-XXXXXX');
        $this->assertFalse($ok3);
        $this->assertCount(10, $left3);
    }

    public function testEncryptDecryptRoundTrip(): void
    {
        $plain = Totp::generateSecret();
        $enc = Totp::encrypt($plain);

        $this->assertNotSame($plain, $enc);
        $this->assertStringStartsWith('v2:', $enc);
        $this->assertSame($plain, Totp::decrypt($enc));
    }

    public function testEncryptionRejectsTamperedCiphertext(): void
    {
        $enc = Totp::encrypt(Totp::generateSecret());
        $raw = (string) base64_decode(substr($enc, 3), true);

        // Портим последний байт шифротекста: тег GCM должен не сойтись.
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0x01);

        $this->assertSame('', Totp::decrypt('v2:' . base64_encode($raw)));
    }

    public function testDecryptRejectsUnknownFormat(): void
    {
        $this->assertSame('', Totp::decrypt('not-a-secret'));
        $this->assertSame('', Totp::decrypt(base64_encode(random_bytes(32))));
    }

    public function testRecoveryAcceptsCodeWithoutDashAndLowercase(): void
    {
        $recovery = Totp::generateRecoveryCodes(1);
        $plain = $recovery[0]['plain'];

        [$left, $ok] = Totp::verifyAndConsumeRecovery(
            [$recovery[0]['hash']],
            strtolower(str_replace('-', '', $plain))
        );

        $this->assertTrue($ok);
        $this->assertSame([], $left);
    }

    public function testMatchedStepReturnsCurrentStepForOwnCode(): void
    {
        $secret = Totp::generateSecret();
        $code = Totp::code($secret, time());

        $this->assertSame(intdiv(time(), Totp::PERIOD), Totp::matchedStep($secret, $code));
        $this->assertNull(Totp::matchedStep($secret, '000000'));
    }
}
