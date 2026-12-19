<?php

declare(strict_types=1);

namespace App\Services\Consent;

use App\Services\Admin\LegalPages;
use App\Services\Analytics\Analytics;
use App\Services\I18n\TranslatorService;

/**
 * Согласие посетителя на необязательные cookies и сторонние сервисы.
 *
 * Сервер не читает cookie согласия при рендере страницы: HTML одинаков для
 * всех и может лежать в PageCache. Решение принимает consent.js на клиенте,
 * он же сообщает analytics.js, можно ли загружать счётчики.
 */
final class Consent
{
    public const COOKIE = 'mts_consent';

    public const MAX_AGE_DAYS = 180;

    public static function enabled(): bool
    {
        try {
            return \App\Repositories\SettingsLocator::get()->flag('consent.enabled');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function version(): string
    {
        try {
            $version = trim((string) \App\Repositories\SettingsLocator::get()->get('consent.version', '1'));
        } catch (\Throwable) {
            $version = '1';
        }

        return $version !== '' ? $version : '1';
    }

    /**
     * Нужен ли баннер: согласие включено и есть необязательные счётчики.
     * Капча относится к необходимым сервисам и согласием не управляется.
     */
    public static function needed(): bool
    {
        if (!self::enabled()) {
            return false;
        }

        try {
            return Analytics::enabled() !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Конфигурация для consent.js.
     *
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        $t = TranslatorService::instance();
        $policy = LegalPages::privacyPage();

        return [
            'version' => self::version(),
            'cookie' => self::COOKIE,
            'maxAgeDays' => self::MAX_AGE_DAYS,
            'policyUrl' => $policy !== null ? '/' . $policy['slug'] : '',
            'labels' => [
                'title' => $t->t('consent.title'),
                'text' => $t->t('consent.text'),
                'necessary_title' => $t->t('consent.necessary_title'),
                'necessary_desc' => $t->t('consent.necessary_desc'),
                'analytics_title' => $t->t('consent.analytics_title'),
                'analytics_desc' => $t->t('consent.analytics_desc'),
                'accept_all' => $t->t('consent.accept_all'),
                'only_necessary' => $t->t('consent.only_necessary'),
                'save' => $t->t('consent.save'),
                'close' => $t->t('consent.close'),
                'policy' => $t->t('consent.policy'),
            ],
        ];
    }

    /** Маркер, стили и first-party скрипт баннера; пустая строка, если не нужен. */
    public static function head(): string
    {
        if (!self::needed()) {
            return '';
        }

        $json = json_encode(
            self::config(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        if (!is_string($json)) {
            return '';
        }

        $script = '/assets/js/consent.js';
        $style = '/assets/css/consent.css';
        $scriptVersion = is_file(dirname(__DIR__, 3) . '/public' . $script)
            ? (int) filemtime(dirname(__DIR__, 3) . '/public' . $script)
            : 1;
        $styleVersion = is_file(dirname(__DIR__, 3) . '/public' . $style)
            ? (int) filemtime(dirname(__DIR__, 3) . '/public' . $style)
            : 1;

        return '<link rel="stylesheet" href="' . $style . '?v=' . $styleVersion . '">'
            . '<div id="consent-config" data-consent="'
            . htmlspecialchars($json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '" hidden></div>'
            . '<script src="' . $script . '?v=' . $scriptVersion . '" defer></script>';
    }
}
