<?php

declare(strict_types=1);

namespace App\Services\Themes;

/**
 * Какие шаблоны тема не имеет права подменять.
 *
 * Админка, вход/регистрация и страницы ошибок всегда берутся из `themes/default`:
 * иначе сломанная или чужая тема ломает управление сайтом и вход в него.
 */
final class ThemeTemplatePolicy
{
    /** Префиксы путей, закрытых для активной темы. */
    private const PROTECTED_PREFIXES = ['admin/', 'auth/', 'errors/'];

    /** Отдельные шаблоны вне префиксов. */
    private const PROTECTED_NAMES = ['maintenance'];

    public static function isProtected(string $name): bool
    {
        $name = ltrim(str_replace('\\', '/', $name), '/');

        if (str_ends_with($name, '.twig')) {
            $name = substr($name, 0, -5);
        }

        if (in_array($name, self::PROTECTED_NAMES, true)) {
            return true;
        }

        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
