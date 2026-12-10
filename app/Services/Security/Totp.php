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
        $code = trim($code);
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return false;
        }

        $now = time();

        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals(self::code($base32Secret, $now + $i * self::PERIOD), $code)) {
                return true;
            }
        }

        return false;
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
            $codes[] = ['plain' => $pretty, 'hash' => hash('sha256', strtoupper($pretty))];
        }

        return $codes;
    }

    /**
     * Проверить recovery-код: сравнить хеш, при совпадении пометить использованным.
     *
     * @param array<string> $hashes хеши из БД
     * @return array{array<int, string>|null, bool} оставшиеся хеши (или null — без изменений) и успех
     */
    public static function verifyAndConsumeRecovery(array $hashes, string $code): array
    {
        $normalized = strtoupper(trim($code));
        // Код можно вводить с дефисом, без него или с пробелами — приводим
        // к тому виду, в котором хранится хеш: XXXXXX-XXXXXX.
        $compact = (string) preg_replace('/[^A-Z0-9]/', '', $normalized);
        $candidates = [$normalized];
        if (strlen($compact) === self::RECOVERY_LENGTH) {
            $candidates[] = substr($compact, 0, 6) . '-' . substr($compact, 6);
        }

        foreach ($hashes as $i => $hash) {
            foreach (array_unique($candidates) as $candidate) {
                if (hash_equals((string) $hash, hash('sha256', $candidate))) {
                    // Удаляем использованный код.
                    unset($hashes[$i]);

                    return [array_values($hashes), true];
                }
            }
        }

        return [$hashes, false];
    }

    /**
     * Расшифровать сохранённый секрет. Если хранился в открытом виде — вернуть как есть.
     */
    public static function encrypt(string $plain): string
    {
        $key = SigningKey::get();
        $iv = random_bytes(16);

        $cipher = openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        return base64_encode($iv . $cipher);
    }

    public static function decrypt(string $stored): string
    {
        $key = SigningKey::get();
        $raw = base64_decode($stored, true);
        if ($raw === false || strlen($raw) < 16) {
            return '';
        }

        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        return is_string($plain) ? $plain : '';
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