<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * TOTP (RFC 6238) — одноразовые коды из секрета и текущего времени.
 *
 * Реализован на встроенных функциях PHP, без внешних библиотек:
 * base32-секрет, HMAC-SHA1 через hash_hmac, 6-значные коды.
 * Используется для двухфакторной аутентификации администратора.
 */
final class Totp
{
    /** Длина кода. */
    public const DIGITS = 6;

    /** Шаг времени, секунды. */
    public const PERIOD = 30;

    /** Сколько соседних шагов принимать (устойчивость к рассинхрону часов). */
    public const WINDOW = 1;

    /** Кол-во recovery-кодов. */
    public const RECOVERY_COUNT = 10;

    /** Длина recovery-кода (символов). */
    public const RECOVERY_LENGTH = 12;

    /** Префикс версии зашифрованного секрета. */
    private const ENC_PREFIX = 'v2:';

    /**
     * Создать случайный base32-секрет (стандартная длина 32 символа).
     */
    public static function generateSecret(int $length = 32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = '';
        $max = strlen($alphabet) - 1;

        for ($i = 0; $i < $length; $i++) {
            $secret .= $alphabet[random_int(0, $max)];
        }

        return $secret;
    }

    /**
     * Текущий TOTP-код для секрета на заданный момент времени.
     */
    public static function code(string $base32Secret, ?int $time = null): string
    {
        $time ??= time();
        $counter = intdiv($time, self::PERIOD);

        // 8-байтовый big-endian счётчик.
        $counterBytes = pack('J', $counter);

        $key = self::base32Decode($base32Secret);
        $hash = hash_hmac('sha1', $counterBytes, $key, true);

        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        $otp = $binary % (10 ** self::DIGITS);

        return str_pad((string) $otp, self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Проверить введённый код против секрета (с окном по времени).
     */
    public static function verify(string $base32Secret, string $code, int $window = self::WINDOW): bool
    {
        return self::matchedStep($base32Secret, $code, $window) !== null;
    }

    /**
     * Номер шага времени, на котором код совпал (или null).
     *
     * Нужен для защиты от повторного использования: вызывающий код
     * запоминает возвращённый шаг и не принимает тот же (или более ранний).
     */
    public static function matchedStep(string $base32Secret, string $code, int $window = self::WINDOW): ?int
    {
        $code = trim($code);
        if (preg_match('/^\d{' . self::DIGITS . '}$/', $code) !== 1) {
            return null;
        }

        $now = time();
        $current = intdiv($now, self::PERIOD);

        for ($i = -$window; $i <= $window; $i++) {
            $step = $current + $i;
            if (hash_equals(self::code($base32Secret, $step * self::PERIOD), $code)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * URI для QR-кода (otpauth://).
     */
    public static function otpauthUri(string $label, string $issuer, string $base32Secret): string
    {
        $labelEnc = rawurlencode($label);
        $issuerEnc = rawurlencode($issuer);

        return 'otpauth://totp/' . $issuerEnc . ':' . $labelEnc
            . '?secret=' . $base32Secret
            . '&issuer=' . $issuerEnc
            . '&digits=' . self::DIGITS
            . '&period=' . self::PERIOD;
    }

    /**
     * Сгенерировать набор recovery-кодов.
     *
     * @return array<int, array{plain:string, hash:string}>
     */
    public static function generateRecoveryCodes(int $count = self::RECOVERY_COUNT): array
    {
        $codes = [];
        $alphabet = 'ABCDEFGHIJKLMNPQRSTUVWXYZ23456789'; // без O и 1, чтобы не путать

        for ($i = 0; $i < $count; $i++) {
            $plain = '';
            $max = strlen($alphabet) - 1;
            for ($j = 0; $j < self::RECOVERY_LENGTH; $j++) {
                $plain .= $alphabet[random_int(0, $max)];
            }
            // Вставляем дефис для читаемости: XXXXXX-XXXXXX.
            $pretty = substr($plain, 0, 6) . '-' . substr($plain, 6);
            $codes[] = ['plain' => $pretty, 'hash' => self::hashRecovery($pretty)];
        }

        return $codes;
    }

    /**
     * Хеш recovery-кода для хранения (медленный, с солью).
     */
    public static function hashRecovery(string $plain): string
    {
        return password_hash(strtoupper(trim($plain)), PASSWORD_DEFAULT);
    }

    /**
     * Проверить recovery-код: сравнить хеш, при совпадении пометить использованным.
     *
     * @param array<string> $hashes хеши из БД
     * @return array{array<int, string>, bool} оставшиеся хеши и успех
     */
    public static function verifyAndConsumeRecovery(array $hashes, string $code): array
    {
        $normalized = strtoupper(trim($code));
        // Код можно вводить с дефисом, без него или с пробелами — приводим
        // к тому виду, в котором он был сохранён: XXXXXX-XXXXXX.
        $compact = (string) preg_replace('/[^A-Z0-9]/', '', $normalized);
        $candidates = [$normalized];
        if (strlen($compact) === self::RECOVERY_LENGTH) {
            $candidates[] = substr($compact, 0, 6) . '-' . substr($compact, 6);
        }
        $candidates = array_values(array_unique($candidates));

        foreach ($hashes as $i => $hash) {
            foreach ($candidates as $candidate) {
                if (password_verify($candidate, (string) $hash)) {
                    // Удаляем использованный код.
                    unset($hashes[$i]);

                    return [array_values($hashes), true];
                }
            }
        }

        return [$hashes, false];
    }

    /**
     * Зашифровать секрет для хранения в БД (AES-256-GCM, с тегом аутентичности).
     *
     * Формат v2: "v2:" + base64(IV(12) . TAG(16) . CIPHERTEXT).
     * Ключ выводится из SigningKey через SHA-256 (фиксированные 32 байта).
     */
    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(
            $plain,
            'aes-256-gcm',
            self::encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            16
        );

        if (!is_string($cipher) || $tag === '') {
            throw new \RuntimeException('Не удалось зашифровать секрет TOTP.');
        }

        return self::ENC_PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $stored): string
    {
        if (!str_starts_with($stored, self::ENC_PREFIX)) {
            return '';
        }

        $raw = base64_decode(substr($stored, strlen(self::ENC_PREFIX)), true);
        if ($raw === false || strlen($raw) < 28) {
            return '';
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);

        $plain = openssl_decrypt(
            $cipher,
            'aes-256-gcm',
            self::encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        return is_string($plain) ? $plain : '';
    }

    private static function encryptionKey(): string
    {
        return hash('sha256', SigningKey::get(), true);
    }

    /**
     * Декодировать base32 в бинарную строку.
     */
    private static function base32Decode(string $base32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $base32 = strtoupper(str_replace(['=', ' '], '', $base32));
        $binary = '';
        $buffer = 0;
        $bits = 0;

        for ($i = 0, $len = strlen($base32); $i < $len; $i++) {
            $char = $base32[$i];
            $position = strpos($alphabet, $char);
            if ($position === false) {
                continue;
            }
            $buffer = ($buffer << 5) | $position;
            $bits += 5;

            if ($bits >= 8) {
                $bits -= 8;
                $binary .= chr(($buffer >> $bits) & 0xFF);
            }
        }

        return $binary;
    }
}
