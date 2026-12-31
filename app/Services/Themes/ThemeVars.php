<?php

declare(strict_types=1);

namespace App\Services\Themes;

use App\Services\Settings\TypedSettings;

/**
 * CSS-переменные активной темы отдельным файлом.
 *
 * Раньше они выводились в `<style>` внутри страницы. Отдельный адрес
 * `/theme.css` позволяет включить строгую CSP для стилей (без 'unsafe-inline')
 * и не мешает кэшировать страницы.
 */
final class ThemeVars
{
    public function __construct(
        private readonly ThemeManager $themes,
        private readonly TypedSettings $settings,
    ) {
    }

    /** CSS с переменными темы и акцентом. */
    public function css(): string
    {
        $vars = [
            '--m-accent-base' => self::clean((string) $this->settings->get('design.accent', '#4f46e5')),
        ];

        $themes = $this->themes;
        foreach ($themes->tokens($themes->active()) as $name => $value) {
            $vars['--theme-' . self::name((string) $name)] = self::clean((string) $value);
        }

        $body = '';
        foreach ($vars as $name => $value) {
            if ($value !== '') {
                $body .= $name . ':' . $value . ';';
            }
        }

        return '@layer tokens{:root{' . $body . '}}';
    }

    /** Версия CSS для ссылки: меняется вместе с настройками оформления. */
    public function version(): string
    {
        $accent = (string) $this->settings->get('design.accent', '#4f46e5');
        $tokens = (string) json_encode($this->themes->tokens($this->themes->active()));

        return substr(sha1($accent . '|' . $tokens), 0, 12);
    }

    /** Имя переменной: только буквы, цифры, дефис и подчёркивание. */
    private static function name(string $name): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
    }

    /**
     * Значение CSS без возможности выйти за пределы объявления.
     *
     * Разрешены цвет, число и простые функции (rgb/hsl/var); всё, что содержит
     * скобки объявления, кавычки или угловые скобки, отбрасывается.
     */
    private static function clean(string $value): string
    {
        $value = trim($value);

        if ($value === '' || mb_strlen($value) > 120) {
            return '';
        }

        if (preg_match('/[;{}<>"\']/', $value) === 1) {
            return '';
        }

        if (preg_match('/^[#a-zA-Z0-9\s.,%()\/_-]+$/', $value) !== 1) {
            return '';
        }

        return $value;
    }
}
