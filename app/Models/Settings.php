<?php

declare(strict_types=1);

namespace App\Models;

use App\Repositories\SettingsLocator;
use App\Services\Settings\TypedSettings;

/**
 * Совместимый статический фасад настроек сайта.
 *
 * Хранение и кэш вынесены в DbSettingsRepository, типы и значения по
 * умолчанию — в SettingsSchema, а типизированный доступ — в TypedSettings.
 * Новый код должен получать TypedSettings через DI-контейнер.
 */
final class Settings
{
    /**
     * Значения по умолчанию для совместимости; источник истины — config/settings.php.
     *
     * @deprecated Используйте SettingsSchema::defaults().
     */
    public const DEFAULTS = [
        'plugins.require_signature' => '1',
        'plugins.trusted_keys' => '',
        'site.name' => 'Мой блог',
        'site.logo' => '',
        'analytics.metrika_id' => '',
        'analytics.google_id' => '',
        'consent.enabled' => '1',
        'consent.version' => '1',
        'legal.privacy_page' => '',
        'site.description' => '',
        'site.posts_per_page' => '10',
        'site.registration_enabled' => '1',
        'site.default_lang' => 'ru',
        'site.blog_mode' => 'personal',
        'site.donate_mode' => 'author',
        'site.donate_domains_enabled' => '0',
        'site.donate_allowed_domains' => 'boosty.to, donationalerts.com, yoomoney.ru, cloudtips.ru',
        'content_i18n.enabled' => '0',
        'content_i18n.url_strategy' => 'none',
        'content_i18n.default_locale_prefix' => '0',
        'content_i18n.locales' => '',
        'site.access_mode' => 'open',
        'site.access_password_hash' => '',
        'site.access_version' => '1',
        'site.noindex' => '0',
        'comments.enabled' => '1',
        'comments.moderation' => '1',
        'comments.guests_allowed' => '1',
        'comments.min_length' => '3',
        'comments.mode' => 'threaded',
        'comments.max_depth' => '3',
        'antispam.mode' => 'soft',
        'antispam.honeypot' => '1',
        'antispam.min_seconds' => '3',
        'antispam.rate_count' => '5',
        'antispam.rate_window' => '600',
        'antispam.max_links' => '2',
        'antispam.stopwords' => '',
        'reactions.posts_mode' => 'off',
        'reactions.comments_mode' => 'off',
        'reactions.posts' => '0',
        'reactions.comments' => '0',
        'reactions.mode' => 'likes',
        'reactions.kinds' => 'like,heart,fire,laugh',
        'reactions.guests' => '1',
        'media.max_mb' => '12',
        'media.quality' => '82',
        'seo.title_template' => '{title} — {site}',
        'seo.author_url_format' => 'author',
        'seo.description_default' => '',
        'seo.og_image' => '',
        'seo.tags_min_posts' => '3',
        'seo.indexnow_enabled' => '1',
        'seo.indexnow_key' => '',
        'seo.webmaster_token' => '',
        'seo.webmaster_host_id' => '',
        'service.maintenance' => '0',
        'service.demo' => '0',
        'captcha.provider' => 'none',
        'captcha.recaptcha_site' => '',
        'captcha.recaptcha_secret' => '',
        'captcha.smartcaptcha_site' => '',
        'captcha.smartcaptcha_secret' => '',
        'captcha.on_register' => '1',
        'captcha.on_login' => '0',
        'captcha.on_comment' => '0',
        'captcha.on_contact' => '0',
        'captcha.on_questions' => '0',
        'mail.transport' => 'none',
        'mail.host' => '',
        'mail.port' => '587',
        'mail.secure' => 'tls',
        'mail.user' => '',
        'mail.pass' => '',
        'mail.from' => '',
        'mail.from_name' => '',
        'mail.notify_email' => '',
        'mail.notify_comments' => '1',
        'backup.s3_enabled' => '0',
        'backup.s3_endpoint' => '',
        'backup.s3_region' => '',
        'backup.s3_bucket' => '',
        'backup.s3_prefix' => '',
        'backup.s3_access_key' => '',
        'backup.s3_secret_key' => '',
        'backup.s3_keep' => '7',
        'site.theme' => 'default',
        'design.accent' => '#4f46e5',
        'design.font' => 'serif',
        'design.width' => 'normal',
        'design.header' => 'split',
        'design.show_masthead' => '1',
        'design.greeting' => '',
        'design.show_cover' => '1',
        'design.show_progress' => '1',
        'design.show_sidebar' => '1',
        'webmention.enabled' => '0',
        'webmention.moderation' => '1',
        'webmention.outgoing' => '0',
        'webmention.verify_source' => '1',
        'webmention.rate_count' => '10',
        'webmention.rate_window' => '600',
        'webmention.mastodon_url' => '',
        'auth.totp_required_roles' => 'admin',
        'auth.totp_allowed_roles' => 'admin',
        'oauth.yandex_enabled' => '0',
        'oauth.yandex_client_id' => '',
        'oauth.yandex_client_secret' => '',
        'oauth.vk_enabled' => '0',
        'oauth.vk_client_id' => '',
        'oauth.vk_service_token' => '',
        'questions.enabled' => '0',
    ];

    private static function service(): TypedSettings
    {
        return SettingsLocator::get();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::service()->get($key, $default);
    }

    /** Значение с учётом значения по умолчанию. */
    public static function value(string $key): string
    {
        return self::service()->value($key);
    }

    /** Флаг «включено» (хранится как 1/0). */
    public static function flag(string $key): bool
    {
        return self::service()->bool($key);
    }

    /** Числовое значение в заданных границах. */
    public static function number(string $key, int $min, int $max): int
    {
        return self::service()->int($key, $min, $max);
    }

    /**
     * Все настройки вместе со значениями по умолчанию.
     *
     * @return array<string, string>
     */
    public static function withDefaults(): array
    {
        return self::service()->withDefaults();
    }

    /**
     * Удалить все настройки с заданным префиксом ключа.
     *
     * Нужно при удалении плагина: его настройки лежат как `plugin.{slug}.*`,
     * и при повторной установке старые значения не должны всплыть.
     */
    public static function removePrefix(string $prefix): int
    {
        return self::service()->removePrefix($prefix);
    }

    public static function set(string $key, string $value): void
    {
        self::service()->set($key, $value);
    }

    /** @param array<string, scalar> $values */
    public static function setMany(array $values): void
    {
        self::service()->setMany($values);
    }

    public static function clearCache(): void
    {
        SettingsLocator::reset();
    }
}
