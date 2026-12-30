<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Repositories\SettingsLocator;

/**
 * Режим донатов сайта (`site.donate_mode`):
 * author — донат в карточке автора относится к автору записи;
 * site — общий донат на поддержку проекта;
 * off — кнопки донатов скрыты и приём донатов отключён.
 */
final class DonationSettings
{
    public const AUTHOR = 'author';
    public const SITE = 'site';
    public const OFF = 'off';

    /** @var list<string> */
    public const MODES = [self::AUTHOR, self::SITE, self::OFF];

    public static function normalize(string $mode): string
    {
        $mode = trim($mode);

        return in_array($mode, self::MODES, true) ? $mode : self::AUTHOR;
    }

    public static function mode(): string
    {
        try {
            $value = SettingsLocator::get()->get('site.donate_mode', self::AUTHOR);
        } catch (\Throwable) {
            return self::AUTHOR;
        }

        return self::normalize((string) $value);
    }

    public static function enabled(): bool
    {
        return self::mode() !== self::OFF;
    }
}
