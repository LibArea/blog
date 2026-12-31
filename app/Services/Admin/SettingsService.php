<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Contracts\Request;
use App\Models\EntryQuery;
use App\Models\Reaction;
use App\Services\Http\AuthorUrl;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\Locales;
use App\Services\Access\SiteAccess;
use App\Services\Profile\DonationUrl;
use App\Services\Analytics\AnalyticsRegistry;
use App\Services\Content\EntryTypes;
use App\Services\OAuth\OAuthRegistry;
use App\Services\Seo\IndexNow;
use App\Services\Security\Captcha;
use App\Services\Security\SpamChecker;
use App\Services\Reactions\ReactionSettings;
use App\Services\Settings\BlogMode;
use App\Services\Settings\TypedSettings;

/**
 * Сбор и нормализация значений формы настроек по разделам.
 */
final class SettingsService
{
    /** @var \Closure(string, array<string, mixed>=): string */
    private \Closure $t;

    /**
     * @param \Closure(string, array<string, mixed>=): string $translator
     */
    public function __construct(
        private readonly Request $request,
        private readonly EntryQuery $entryQuery,
        private readonly TypedSettings $settings,
        \Closure $translator,
    ) {
        $this->t = $translator;
    }

    /** Режим реакций из формы: off | likes | reactions. */
    private function reactionMode(string $field): string
    {
        return ReactionSettings::normalize((string) $this->request->post($field)->asString());
    }

    /** Разрешённые виды реакций из формы (строка через запятую). */
    private function reactionKinds(): string
    {
        $raw = $this->request->post('reactions_kinds')->value();
        $list = is_array($raw) ? $raw : [(string) $raw];
        $kinds = array_values(array_intersect(Reaction::KINDS, array_map('strval', $list)));

        return implode(',', $kinds === [] ? ['like'] : $kinds);
    }

    /** Привести URL профиля к каноническому виду или вернуть пустую строку. */
    private function normalizeProfileUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $url)) {
            return '';
        }

        return mb_substr($url, 0, 500);
    }

    /** Нормализовать URL до http(s) и обрезать до заданной длины. */
    private function normalizeUrl(string $url, int $max = 500): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $url)) {
            return '';
        }

        return mb_substr(rtrim($url, '/'), 0, $max);
    }

    /** Версия текста согласия: короткий безопасный идентификатор. */
    private function consentVersion(): string
    {
        $raw = trim((string) $this->request->post('consent_version')->value());
        $clean = preg_replace('/[^0-9A-Za-z._-]/', '', $raw) ?? '';
        $clean = trim($clean, '.-_');

        return $clean !== '' ? mb_substr($clean, 0, 20) : '1';
    }

    /** Разрешённый список ролей из чекбоксов. */
    private function roleList(string $field, string $default): string
    {
        $raw = $this->request->post($field)->value();
        $list = is_array($raw) ? $raw : [];
        $roles = ['admin', 'moderator', 'user'];
        $kept = [];
        foreach ($list as $value) {
            $value = (string) $value;
            if (in_array($value, $roles, true) && !in_array($value, $kept, true)) {
                $kept[] = $value;
            }
        }

        return implode(',', $kept !== [] ? $kept : [$default]);
    }

    /**
     * Доверенные ключи издателей из textarea: JSON {отпечаток: PEM}.
     *
     * @return string|null нормализованный JSON или null при ошибке
     */
    private function pluginKeys(): ?string
    {
        // value(), а не asString(): тот экранирует кавычки и ломает JSON.
        $raw = trim((string) $this->request->post('plugin_trusted_keys')->value());

        if ($raw === '') {
            return '';
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }

        $keys = [];
        foreach ($data as $id => $pem) {
            if (!is_string($id) || !is_string($pem)) {
                return null;
            }

            if (\App\Services\Plugins\PluginSignature::fingerprint($pem) !== $id) {
                return null;
            }

            $keys[$id] = $pem;
        }

        return (string) json_encode($keys, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /**
     * @return array{status: 'ok'|'error', error: ?string, section: string, values: array<string, string>}
     */
    public function collect(): array
    {
        $section = trim((string) $this->request->post('section')->asString());
        // Старая вкладка «Капча» переехала в «Антиспам».
        if ($section === 'captcha') {
            $section = 'antispam';
        }

        $values = match ($section) {
            'site' => $this->siteValues(),
            'types' => $this->typesValues(),
            'languages' => $this->languagesValues(),
            'comments' => $this->commentsValues(),
            'questions' => $this->questionsValues(),
            'reactions' => $this->reactionsValues(),
            'media' => $this->mediaValues(),
            'seo' => $this->seoValues(),
            'analytics' => $this->analyticsValues(),
            'service' => $this->serviceValues(),
            'access' => $this->accessValues(),
            'oauth' => $this->oauthValues(),
            'antispam' => $this->antispamValues(),
            'mail' => $this->mailValues(),
            'webmention' => $this->webmentionValues(),
            'plugins' => $this->pluginValues(),
            'backup' => $this->backupValues(),
            'auth' => $this->authValues(),
            default => [],
        };

        if ($values === []) {
            return $this->errorResult($section, ($this->t)('admin.unknown_settings_section'));
        }

        if ($section === 'plugins') {
            $keys = $this->pluginKeys();
            if ($keys === null) {
                return $this->errorResult($section, ($this->t)('admin.plugin_keys_invalid'));
            }

            $values['plugins.trusted_keys'] = $keys;
        }

        if ($section === 'analytics') {
            $validated = $this->validateAnalytics($values);
            if (is_string($validated)) {
                return $this->errorResult($section, $validated);
            }
            $values = $validated;
        }

        if ($section === 'access') {
            $validated = $this->validateAccessPassword($values);
            if (is_string($validated)) {
                return $this->errorResult($section, $validated);
            }
            $values = $validated;
        }

        if ($section === 'site' && ($values['site.name'] ?? '') === '') {
            return $this->errorResult($section, ($this->t)('admin.site_name_required'));
        }

        if (
            $section === 'site'
            && ($values['site.donate_domains_enabled'] ?? '0') === '1'
            && ($values['site.donate_allowed_domains'] ?? '') === ''
        ) {
            return $this->errorResult($section, ($this->t)('admin.donate_domains_required'));
        }

        return ['status' => 'ok', 'error' => null, 'section' => $section, 'values' => $values];
    }

    /**
     * @return array{status: 'error', error: string, section: string, values: array<string, string>}
     */
    private function errorResult(string $section, string $error): array
    {
        return [
            'status' => 'error',
            'error' => $error,
            'section' => $section,
            'values' => [],
        ];
    }

    /** Флаг формы «включено»: 1 или 0. */
    private function flag(string $name): string
    {
        return trim((string) $this->request->post($name)->asString()) === '1' ? '1' : '0';
    }

    /** @return array<string, string> */
    private function siteValues(): array
    {
        return [
            'site.name' => mb_substr(trim((string) $this->request->post('site_name')->asString()), 0, 150),
            'site.description' => mb_substr(trim((string) $this->request->post('site_description')->asString()), 0, 255),
            'site.posts_per_page' => (string) max(1, min(100, $this->request->post('posts_per_page')->asPositiveInt() ?: 10)),
            'site.registration_enabled' => $this->flag('registration_enabled'),
            'site.default_lang' => Locales::canonical(
                trim((string) $this->request->post('default_lang')->asString())
            ) ?? Locales::default(),
            'site.blog_mode' => $this->blogMode(),
            'site.donate_mode' => $this->donateMode(),
            'site.donate_domains_enabled' => $this->flag('site_donate_domains_enabled'),
            'site.donate_allowed_domains' => DonationUrl::normalizeDomainListInput(
                (string) $this->request->post('site_donate_allowed_domains')->value()
            ),
        ];
    }

    /** Режим блога из формы: personal | collective. */
    private function blogMode(): string
    {
        $mode = trim((string) $this->request->post('site_blog_mode')->asString());

        return BlogMode::normalize($mode);
    }

    /** Режим донатов из формы: author | site | off. */
    private function donateMode(): string
    {
        $mode = trim((string) $this->request->post('site_donate_mode')->asString());

        return in_array($mode, ['author', 'site', 'off'], true) ? $mode : 'author';
    }

    /** @return array<string, string> */
    private function languagesValues(): array
    {
        return [
            'content_i18n.enabled' => $this->flag('content_i18n_enabled'),
            'content_i18n.url_strategy' => $this->flag('content_i18n_enabled') === '1' ? 'prefix' : 'none',
            'content_i18n.default_locale_prefix' => $this->flag('content_i18n_default_locale_prefix'),
            'content_i18n.locales' => $this->contentLocaleList(),
        ];
    }

    /** @return array<string, string> */
    private function commentsValues(): array
    {
        return [
            'comments.enabled' => $this->flag('comments_enabled'),
            'comments.moderation' => $this->flag('comments_moderation'),
            'comments.guests_allowed' => $this->flag('comments_guests'),
            'comments.min_length' => (string) max(1, min(500, $this->request->post('comments_min_length')->asPositiveInt() ?: 3)),
            'comments.mode' => trim((string) $this->request->post('comments_mode')->asString()) === 'flat' ? 'flat' : 'threaded',
            'comments.max_depth' => (string) max(1, min(5, $this->request->post('comments_max_depth')->asPositiveInt() ?: 3)),
        ];
    }

    /**
     * Возможности типов записей из вкладки «Типы записей».
     *
     * Единственное место хранения — `types.{type}.{capability}`.
     *
     * @return array<string, string>
     */
    private function typesValues(): array
    {
        $raw = $this->request->post('type_flags')->value();
        $input = is_array($raw) ? $raw : [];
        $values = [];

        foreach (EntryTypes::all() as $type => $config) {
            $type = (string) $type;
            $submitted = $input[$type] ?? [];
            $submitted = is_array($submitted) ? $submitted : [];

            foreach (EntryTypes::CAPABILITIES as $capability) {
                $values['types.' . $type . '.' . $capability] = (string) ($submitted[$capability] ?? '') === '1' ? '1' : '0';
            }

            $sort = trim((string) ($submitted['comments_sort'] ?? ''));
            $values['types.' . $type . '.comments_sort'] = $sort === 'best' ? 'best' : 'new';
        }

        return $values;
    }

    /** @return array<string, string> */
    private function questionsValues(): array
    {
        return [
            'questions.enabled' => $this->flag('questions_enabled'),
        ];
    }

    /** @return array<string, string> */
    private function reactionsValues(): array
    {
        $postsMode = $this->reactionMode('reactions_posts_mode');
        $commentsMode = $this->reactionMode('reactions_comments_mode');

        return [
            'reactions.posts_mode' => $postsMode,
            'reactions.comments_mode' => $commentsMode,
            // Старые ключи пишем тоже: их читают темы прошлых версий.
            'reactions.posts' => $postsMode !== ReactionSettings::OFF ? '1' : '0',
            'reactions.comments' => $commentsMode !== ReactionSettings::OFF ? '1' : '0',
            'reactions.mode' => $postsMode === ReactionSettings::REACTIONS || $commentsMode === ReactionSettings::REACTIONS ? 'reactions' : 'likes',
            'reactions.kinds' => $this->reactionKinds(),
            'reactions.guests' => $this->flag('reactions_guests'),
        ];
    }

    /** @return array<string, string> */
    private function mediaValues(): array
    {
        return [
            'media.max_mb' => (string) max(1, min(64, $this->request->post('media_max_mb')->asPositiveInt() ?: 12)),
            'media.quality' => (string) max(40, min(95, $this->request->post('media_quality')->asPositiveInt() ?: 82)),
        ];
    }

    /** @return array<string, string> */
    private function seoValues(): array
    {
        return [
            'seo.author_url_format' => AuthorUrl::normalizeFormat($this->request->post('seo_author_url_format')->asString()),
            'seo.title_template' => mb_substr(trim((string) $this->request->post('seo_title_template')->asString()), 0, 120),
            'seo.description_default' => mb_substr(trim((string) $this->request->post('seo_description_default')->asString()), 0, 255),
            'seo.og_image' => mb_substr(trim((string) $this->request->post('seo_og_image')->asString()), 0, 255),
            'seo.tags_min_posts' => (string) max(0, min(50, $this->request->post('seo_tags_min_posts')->asPositiveInt())),
            'seo.indexnow_enabled' => $this->flag('seo_indexnow_enabled'),
            'seo.indexnow_key' => IndexNow::normalizeKey((string) $this->request->post('seo_indexnow_key')->value()),
            'seo.webmaster_token' => mb_substr(trim((string) $this->request->post('seo_webmaster_token')->asString()), 0, 500),
            'seo.webmaster_host_id' => mb_substr(trim((string) $this->request->post('seo_webmaster_host_id')->asString()), 0, 150),
        ];
    }

    /** @return array<string, string> */
    private function analyticsValues(): array
    {
        return [
            'analytics.metrika_id' => mb_substr(trim((string) $this->request->post('analytics_metrika_id')->asString()), 0, 32),
            'analytics.google_id' => mb_substr(trim((string) $this->request->post('analytics_google_id')->asString()), 0, 32),
            'consent.enabled' => $this->flag('consent_enabled'),
            'consent.version' => $this->consentVersion(),
            'legal.privacy_page' => (string) max(0, $this->request->post('legal_privacy_page')->asPositiveInt()),
        ];
    }

    /** @return array<string, string> */
    private function serviceValues(): array
    {
        return [
            'service.maintenance' => $this->flag('maintenance'),
            'service.demo' => $this->flag('demo'),
        ];
    }

    /** @return array<string, string> */
    private function accessValues(): array
    {
        return [
            'site.access_mode' => SiteAccess::normalizedMode((string) $this->request->post('site_access_mode')->asString()),
            'site.noindex' => $this->flag('site_noindex'),
        ];
    }

    /** @return array<string, string> */
    private function antispamValues(): array
    {
        $spamMode = trim((string) $this->request->post('antispam_mode')->asString());
        $provider = trim((string) $this->request->post('captcha_provider')->asString());

        return [
            'antispam.mode' => in_array($spamMode, SpamChecker::MODES, true) ? $spamMode : 'soft',
            'antispam.honeypot' => $this->flag('antispam_honeypot'),
            'antispam.min_seconds' => (string) max(0, min(60, $this->request->post('antispam_min_seconds')->asPositiveInt())),
            'antispam.rate_count' => (string) max(1, min(100, $this->request->post('antispam_rate_count')->asPositiveInt() ?: 5)),
            'antispam.rate_window' => (string) max(60, min(86400, $this->request->post('antispam_rate_window')->asPositiveInt() ?: 600)),
            'antispam.max_links' => (string) max(0, min(20, $this->request->post('antispam_max_links')->asPositiveInt())),
            'antispam.stopwords' => mb_substr(trim((string) $this->request->post('antispam_stopwords')->asString()), 0, 5000),
            'captcha.provider' => in_array($provider, Captcha::PROVIDERS, true) ? $provider : 'none',
            'captcha.recaptcha_site' => mb_substr(trim((string) $this->request->post('captcha_recaptcha_site')->asString()), 0, 150),
            'captcha.recaptcha_secret' => mb_substr(trim((string) $this->request->post('captcha_recaptcha_secret')->asString()), 0, 150),
            'captcha.smartcaptcha_site' => mb_substr(trim((string) $this->request->post('captcha_smartcaptcha_site')->asString()), 0, 150),
            'captcha.smartcaptcha_secret' => mb_substr(trim((string) $this->request->post('captcha_smartcaptcha_secret')->asString()), 0, 150),
            'captcha.on_register' => $this->flag('captcha_register'),
            'captcha.on_login' => $this->flag('captcha_login'),
            'captcha.on_comment' => $this->flag('captcha_comment'),
            'captcha.on_contact' => $this->flag('captcha_contact'),
            'captcha.on_questions' => $this->flag('captcha_questions'),
        ];
    }

    /** @return array<string, string> */
    private function mailValues(): array
    {
        $transport = trim((string) $this->request->post('mail_transport')->asString());
        $secure = trim((string) $this->request->post('mail_secure')->asString());

        return [
            'mail.transport' => in_array($transport, ['none', 'smtp', 'mail', 'log'], true) ? $transport : 'none',
            'mail.host' => mb_substr(trim((string) $this->request->post('mail_host')->asString()), 0, 150),
            'mail.port' => (string) max(1, min(65535, $this->request->post('mail_port')->asPositiveInt() ?: 587)),
            'mail.secure' => in_array($secure, ['tls', 'ssl', 'none'], true) ? $secure : 'tls',
            'mail.user' => mb_substr(trim((string) $this->request->post('mail_user')->asString()), 0, 150),
            'mail.pass' => mb_substr((string) $this->request->post('mail_pass')->asString(), 0, 150),
            'mail.from' => mb_substr(trim((string) $this->request->post('mail_from')->asString()), 0, 150),
            'mail.from_name' => mb_substr(trim((string) $this->request->post('mail_from_name')->asString()), 0, 150),
            'mail.notify_email' => mb_substr(trim((string) $this->request->post('mail_notify_email')->asString()), 0, 150),
            'mail.notify_comments' => $this->flag('mail_notify_comments'),
        ];
    }

    /** @return array<string, string> */
    private function webmentionValues(): array
    {
        return [
            'webmention.enabled' => $this->flag('webmention_enabled'),
            'webmention.moderation' => $this->flag('webmention_moderation'),
            'webmention.outgoing' => $this->flag('webmention_outgoing'),
            'webmention.verify_source' => $this->flag('webmention_verify_source'),
            'webmention.rate_count' => (string) max(1, min(100, $this->request->post('webmention_rate_count')->asPositiveInt() ?: 10)),
            'webmention.rate_window' => (string) max(60, min(86400, $this->request->post('webmention_rate_window')->asPositiveInt() ?: 600)),
            'webmention.mastodon_url' => $this->normalizeProfileUrl((string) $this->request->post('mastodon_url')->asString()),
        ];
    }

    /** @return array<string, string> */
    private function pluginValues(): array
    {
        return [
            'plugins.require_signature' => $this->flag('plugin_require_signature'),
        ];
    }

    /** @return array<string, string> */
    private function backupValues(): array
    {
        return [
            'backup.s3_enabled' => $this->flag('backup_s3_enabled'),
            'backup.s3_endpoint' => $this->normalizeUrl((string) $this->request->post('backup_s3_endpoint')->asString(), 200),
            'backup.s3_region' => mb_substr(trim((string) $this->request->post('backup_s3_region')->asString()), 0, 50),
            'backup.s3_bucket' => mb_substr(trim((string) $this->request->post('backup_s3_bucket')->asString()), 0, 200),
            'backup.s3_prefix' => mb_substr(trim((string) $this->request->post('backup_s3_prefix')->asString()), 0, 200),
            'backup.s3_access_key' => mb_substr(trim((string) $this->request->post('backup_s3_access_key')->asString()), 0, 200),
            'backup.s3_secret_key' => mb_substr((string) $this->request->post('backup_s3_secret_key')->asString(), 0, 200),
            'backup.s3_keep' => (string) max(1, min(365, $this->request->post('backup_s3_keep')->asPositiveInt() ?: 7)),
        ];
    }

    /** @return array<string, string> */
    private function authValues(): array
    {
        return [
            'auth.totp_required_roles' => $this->roleList('totp_required_roles', 'admin'),
            'auth.totp_allowed_roles' => $this->roleList('totp_allowed_roles', 'admin'),
        ];
    }

    /**
     * Проверить раздел «Аналитика»: страница политики и идентификаторы счётчиков.
     *
     * @param array<string, string> $values
     * @return array<string, string>|string исправленные значения или ключ ошибки
     */
    private function validateAnalytics(array $values): array|string
    {
        $privacyId = (int) ($values['legal.privacy_page'] ?? 0);
        if ($privacyId > 0 && $this->entryQuery->publishedPage($privacyId) === null) {
            $values['legal.privacy_page'] = '0';
        }

        foreach (['analytics.metrika_id' => 'metrika', 'analytics.google_id' => 'google'] as $key => $providerId) {
            $counter = (string) ($values[$key] ?? '');
            $provider = AnalyticsRegistry::get($providerId);
            if ($counter !== '' && ($provider === null || !$provider->isValid($counter))) {
                return ($this->t)('admin.analytics_invalid_id');
            }
        }

        return $values;
    }

    /**
     * Раздел «Доступ»: пароль сайта, хеш и версия для сброса кэша доступа.
     *
     * @param array<string, string> $values
     * @return array<string, string>|string значения или ключ ошибки
     */
    private function validateAccessPassword(array $values): array|string
    {
        $mode = (string) ($values['site.access_mode'] ?? SiteAccess::MODE_OPEN);
        $newPassword = trim((string) $this->request->post('site_access_password')->value());
        $remove = trim((string) $this->request->post('site_access_password_remove')->asString()) === '1';
        $currentHash = (string) $this->settings->get('site.access_password_hash', '');
        $currentVersion = max(1, (int) $this->settings->get('site.access_version', '1'));

        $hash = $currentHash;
        if ($remove) {
            $hash = '';
        } elseif ($newPassword !== '') {
            $hash = password_hash($newPassword, PASSWORD_DEFAULT) ?: '';
        }

        if ($mode === SiteAccess::MODE_PASSWORD && $hash === '') {
            return ($this->t)('admin.site_access_password_required');
        }

        $values['site.access_password_hash'] = $hash;
        $values['site.access_version'] = (string) ($hash !== $currentHash ? $currentVersion + 1 : $currentVersion);

        return $values;
    }

    /** Список языков контента из чекбоксов; язык по умолчанию входит всегда. */
    private function contentLocaleList(): string
    {
        $raw = $this->request->post('content_locales')->value();
        $selected = is_array($raw) ? $raw : [];
        $enabled = [];
        foreach ($selected as $value) {
            if (!is_string($value)) {
                continue;
            }
            $canonical = Locales::canonical($value);
            if ($canonical !== null) {
                $enabled[$canonical] = true;
            }
        }

        $enabled[ContentI18n::defaultLocale()] = true;
        $locales = [];
        foreach (Locales::supported() as $code) {
            if (isset($enabled[$code])) {
                $locales[] = $code;
            }
        }

        return (string) json_encode($locales !== [] ? $locales : [Locales::default()], JSON_UNESCAPED_UNICODE);
    }

    /**
     * Значения вкладки «Вход через ID»: поля всех зарегистрированных провайдеров.
     *
     * Сохраняются только ключи из settings() провайдеров — посторонние поля формы
     * игнорируются.
     *
     * @return array<string, string>
     */
    private function oauthValues(): array
    {
        $raw = $this->request->post('oauth')->value();
        $input = is_array($raw) ? $raw : [];

        $values = [];
        foreach (OAuthRegistry::all() as $provider) {
            $providerId = $provider->id();
            $submitted = $input[$providerId] ?? [];
            $submitted = is_array($submitted) ? $submitted : [];

            foreach ($provider->settings() as $name => $field) {
                $key = $field['key'];
                if ($key === '') {
                    continue;
                }
                if ($field['type'] === 'bool') {
                    $values[$key] = (string) ($submitted[$name] ?? '') === '1' ? '1' : '0';
                } else {
                    $values[$key] = mb_substr(trim((string) ($submitted[$name] ?? '')), 0, 255);
                }
            }
        }

        return $values;
    }
}
