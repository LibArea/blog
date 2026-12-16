<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Services\I18n\TranslatorService;

/**
 * Перевод подписей из манифеста плагина.
 *
 * Строка, начинающаяся с `plugin.`, считается ключом перевода
 * (`plugin.{slug}.key`); обычный текст возвращается как есть.
 */
final class PluginText
{
    public static function translate(string $slug, string $value): string
    {
        $key = trim($value);
        if ($key === '' || !str_starts_with($key, 'plugin.')) {
            return $value;
        }

        return TranslatorService::instance()->pluginText($slug, $key);
    }
}
