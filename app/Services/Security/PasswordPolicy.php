<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Services\I18n\TranslatorService;

/**
 * Требования к паролю при регистрации и смене.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 8;
    public const MAX_LENGTH = 72;

    /** Самые частые пароли — их не пропускаем даже при формальной длине. */
    private const WEAK = [
        '12345678', '123456789', '1234567890', 'password', 'password1', 'password123',
        'qwerty123', 'qwertyui', '11111111', '00000000', 'abc12345', 'iloveyou',
        'admin123', 'admin1234', 'letmein1', 'welcome1', 'welcome123', 'zaq12wsx',
    ];

    /**
     * Проверить пароль. Возвращает текст ошибки или null, если всё в порядке.
     */
    public static function check(string $password, string $email = '', string $username = ''): ?string
    {
        $length = mb_strlen($password);

        if ($length < self::MIN_LENGTH) {
            return TranslatorService::instance()->t('auth.password_too_short', ['min' => self::MIN_LENGTH]);
        }

        if ($length > self::MAX_LENGTH) {
            return TranslatorService::instance()->t('auth.password_too_long', ['max' => self::MAX_LENGTH]);
        }

        if (!preg_match('/[A-Za-zА-Яа-яЁё]/u', $password) || !preg_match('/\d/', $password)) {
            return TranslatorService::instance()->t('auth.password_need_letters_digits');
        }

        $lower = mb_strtolower($password);
        if (in_array($lower, self::WEAK, true)) {
            return TranslatorService::instance()->t('auth.password_common');
        }

        $emailLocal = mb_strtolower((string) strstr($email, '@', true));
        if ($emailLocal !== '' && $lower === $emailLocal) {
            return TranslatorService::instance()->t('auth.password_same_email');
        }

        if ($username !== '' && $lower === mb_strtolower($username)) {
            return TranslatorService::instance()->t('auth.password_same_username');
        }

        return null;
    }
}
