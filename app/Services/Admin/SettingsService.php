<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Reaction;
use App\Services\I18n\TranslatorService;
use App\Services\Security\Captcha;
use App\Services\Themes\ThemeManager;
use Hleb\Reference\RequestInterface;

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
        private readonly RequestInterface $request,
        private readonly ThemeManager $themes,
        \Closure $translator,
    ) {
        $this->t = $translator;
    }

    /** Разрешённые виды реакций из формы (строка через запятую). */
    private function reactionKinds(): string
    {
        $raw = $this->request->post('reactions_kinds')->value();
        $list = is_array($raw) ? $raw : [(string) $raw];
        $kinds = array_values(array_intersect(Reaction::KINDS, array_map('strval', $list)));

        return implode(',', $kinds === [] ? ['like'] : $kinds);
    }

    /**
     * @return array{status: 'ok'|'error', error: ?string, section: string, values: array<string, string>}
     */
    public function collect(): array
    {
        $section = trim((string) $this->request->post('section')->asString());

        $flag = fn (string $name): string =>
            trim((string) $this->request->post($name)->asString()) === '1' ? '1' : '0';

        $values = match ($section) {
            'site' => [
                'site.name' => mb_substr(trim((string) $this->request->post('site_name')->asString()), 0, 150),
                'site.description' => mb_substr(trim((string) $this->request->post('site_description')->asString()), 0, 255),
                'site.posts_per_page' => (string) max(1, min(100, $this->request->post('posts_per_page')->asPositiveInt() ?: 10)),
                'site.registration_enabled' => $flag('registration_enabled'),
                'site.default_lang' => in_array(
                    $lang = trim((string) $this->request->post('default_lang')->asString()),
                    TranslatorService::SUPPORTED,
                    true
                ) ? $lang : TranslatorService::DEFAULT,
            ],
            'comments' => [
                'comments.enabled' => $flag('comments_enabled'),
                'comments.moderation' => $flag('comments_moderation'),
                'comments.guests_allowed' => $flag('comments_guests'),
                'comments.min_length' => (string) max(1, min(500, $this->request->post('comments_min_length')->asPositiveInt() ?: 3)),
                'comments.mode' => trim((string) $this->request->post('comments_mode')->asString()) === 'flat' ? 'flat' : 'threaded',
                'comments.max_depth' => (string) max(1, min(5, $this->request->post('comments_max_depth')->asPositiveInt() ?: 3)),
            ],
            'reactions' => [
                'reactions.posts' => $flag('reactions_posts'),
                'reactions.comments' => $flag('reactions_comments'),
                'reactions.mode' => in_array($mode = trim((string) $this->request->post('reactions_mode')->asString()), ['likes', 'reactions'], true) ? $mode : 'likes',
                'reactions.kinds' => $this->reactionKinds(),
                'reactions.guests' => $flag('reactions_guests'),
            ],
            'media' => [
                'media.max_mb' => (string) max(1, min(64, $this->request->post('media_max_mb')->asPositiveInt() ?: 12)),
                'media.quality' => (string) max(40, min(95, $this->request->post('media_quality')->asPositiveInt() ?: 82)),
            ],
            'seo' => [
                'seo.title_template' => mb_substr(trim((string) $this->request->post('seo_title_template')->asString()), 0, 120),
                'seo.description_default' => mb_substr(trim((string) $this->request->post('seo_description_default')->asString()), 0, 255),
                'seo.og_image' => mb_substr(trim((string) $this->request->post('seo_og_image')->asString()), 0, 255),
            ],
            'service' => [
                'service.maintenance' => $flag('maintenance'),
                'service.demo' => $flag('demo'),
            ],
            'captcha' => [
                'captcha.provider' => in_array($provider = trim((string) $this->request->post('captcha_provider')->asString()), Captcha::PROVIDERS, true) ? $provider : 'none',
                'captcha.recaptcha_site' => mb_substr(trim((string) $this->request->post('captcha_recaptcha_site')->asString()), 0, 150),
                'captcha.recaptcha_secret' => mb_substr(trim((string) $this->request->post('captcha_recaptcha_secret')->asString()), 0, 150),
                'captcha.smartcaptcha_site' => mb_substr(trim((string) $this->request->post('captcha_smartcaptcha_site')->asString()), 0, 150),
                'captcha.smartcaptcha_secret' => mb_substr(trim((string) $this->request->post('captcha_smartcaptcha_secret')->asString()), 0, 150),
                'captcha.on_register' => $flag('captcha_register'),
                'captcha.on_login' => $flag('captcha_login'),
                'captcha.on_comment' => $flag('captcha_comment'),
            ],
            'design' => [
                'site.theme' => $this->themes->exists($theme = trim((string) $this->request->post('theme')->asString())) ? $theme : 'default',
                'design.accent' => preg_match('/^#[0-9a-fA-F]{6}$/', $accent = trim((string) $this->request->post('design_accent')->asString())) ? $accent : '#4f46e5',
                'design.font' => in_array($font = trim((string) $this->request->post('design_font')->asString()), ['sans', 'serif'], true) ? $font : 'serif',
                'design.width' => in_array($width = trim((string) $this->request->post('design_width')->asString()), ['narrow', 'normal', 'wide'], true) ? $width : 'normal',
                'design.header' => in_array($header = trim((string) $this->request->post('design_header')->asString()), ['split', 'centered', 'bare'], true) ? $header : 'split',
                'design.show_masthead' => $flag('design_show_masthead'),
                'design.greeting' => mb_substr(trim((string) $this->request->post('design_greeting')->asString()), 0, 600),
                'design.show_cover' => $flag('design_show_cover'),
                'design.show_progress' => $flag('design_show_progress'),
            ],
            'mail' => [
                'mail.transport' => in_array($transport = trim((string) $this->request->post('mail_transport')->asString()), ['none', 'smtp', 'mail', 'log'], true) ? $transport : 'none',
                'mail.host' => mb_substr(trim((string) $this->request->post('mail_host')->asString()), 0, 150),
                'mail.port' => (string) max(1, min(65535, $this->request->post('mail_port')->asPositiveInt() ?: 587)),
                'mail.secure' => in_array($secure = trim((string) $this->request->post('mail_secure')->asString()), ['tls', 'ssl', 'none'], true) ? $secure : 'tls',
                'mail.user' => mb_substr(trim((string) $this->request->post('mail_user')->asString()), 0, 150),
                'mail.pass' => mb_substr((string) $this->request->post('mail_pass')->asString(), 0, 150),
                'mail.from' => mb_substr(trim((string) $this->request->post('mail_from')->asString()), 0, 150),
                'mail.from_name' => mb_substr(trim((string) $this->request->post('mail_from_name')->asString()), 0, 150),
                'mail.notify_email' => mb_substr(trim((string) $this->request->post('mail_notify_email')->asString()), 0, 150),
                'mail.notify_comments' => $flag('mail_notify_comments'),
            ],
            default => [],
        };

        if ($values === []) {
            return [
                'status' => 'error',
                'error' => ($this->t)('admin.unknown_settings_section'),
                'section' => $section,
                'values' => [],
            ];
        }

        if ($section === 'site' && ($values['site.name'] ?? '') === '') {
            return [
                'status' => 'error',
                'error' => ($this->t)('admin.site_name_required'),
                'section' => $section,
                'values' => [],
            ];
        }

        return ['status' => 'ok', 'error' => null, 'section' => $section, 'values' => $values];
    }
}
