<?php

declare(strict_types=1);

namespace Plugins\Newsletter;

use App\Bootstrap\ContainerFactory;
use App\Models\Db;
use App\Models\EntryAdminQuery;
use App\Repositories\SettingsLocator;
use App\Services\Http\Url;
use App\Services\I18n\TranslatorService;
use App\Services\Mail\Mailer;
use App\Services\Plugins\PluginSettings;

/**
 * Письма рассылки: подтверждение подписки и выпуск записи.
 */
final class NewsletterMailer
{
    public function __construct(private readonly ?EntryAdminQuery $entryAdminQuery = null)
    {
    }

    private const SLUG = 'newsletter';

    /**
     * Письмо-подтверждение подписки (double opt-in).
     *
     * @param array<string, mixed> $subscriber
     */
    public function sendConfirmation(array $subscriber): bool
    {
        $email = strtolower(trim((string) ($subscriber['email'] ?? '')));
        $token = trim((string) ($subscriber['token'] ?? ''));
        if ($email === '' || $token === '' || !$this->mailer()->configured()) {
            return false;
        }

        $site = $this->siteName();
        $subject = $this->t('mail_confirm_subject', ['site' => $site]);
        $link = route_absolute('plugin.newsletter.confirm') . '?token=' . rawurlencode($token);

        $body = '<p>' . self::e($this->t('mail_confirm_intro', ['site' => $site])) . '</p>'
            . '<p><a href="' . self::e($link) . '" style="display:inline-block;padding:10px 18px;background:#4f46e5;color:#ffffff;text-decoration:none;border-radius:6px">'
            . self::e($this->t('mail_confirm_button')) . '</a></p>'
            . '<p style="font-size:13px;color:#6b7280">' . self::e($this->t('mail_confirm_ignore')) . '</p>';

        try {
            return $this->mailer()->send($email, $this->subject($subject), $this->layout($subject, $body));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Письмо выпуска подписчику: заголовок, лид и ссылка на запись + отписка.
     *
     * @param array<string, mixed> $campaign
     * @param array<string, mixed> $subscriber
     */
    public function sendCampaign(array $campaign, array $subscriber): bool
    {
        $email = strtolower(trim((string) ($subscriber['email'] ?? '')));
        if ($email === '' || !$this->mailer()->configured()) {
            return false;
        }

        $postId = (int) ($campaign['entry_id'] ?? 0);
        $post = $postId > 0 ? $this->adminQuery()->findById($postId) : null;
        if ($post === null || !(new NewsletterService())->isPublishable($post)) {
            return false;
        }

        $title = trim((string) ($post['title'] ?? ''));
        $slug = trim((string) ($post['slug'] ?? ''));
        if ($title === '' || $slug === '') {
            return false;
        }

        $site = $this->siteName();
        $url = (new NewsletterService())->entryUrl($post);
        if ($url === '') {
            return false;
        }
        $excerpt = trim((string) ($post['excerpt'] ?? ''));

        $body = '<h1 style="font-size:22px;line-height:1.3;margin:0 0 14px;color:#111827">' . self::e($title) . '</h1>';
        if ($excerpt !== '') {
            $body .= '<p style="margin:0 0 18px;color:#374151">' . nl2br(self::e($excerpt)) . '</p>';
        }
        $body .= '<p style="margin:0 0 22px"><a href="' . self::e($url) . '" style="display:inline-block;padding:10px 18px;background:#4f46e5;color:#ffffff;text-decoration:none;border-radius:6px">'
            . self::e($this->t('mail_reading')) . '</a></p>';

        $headers = ['Precedence: bulk', 'Auto-Submitted: auto-generated'];
        $token = trim((string) ($subscriber['token'] ?? ''));
        $footer = self::e($this->t('mail_footer', ['site' => $site]));
        if ($token !== '') {
            $unsub = route_absolute('plugin.newsletter.unsubscribe') . '?token=' . rawurlencode($token);
            $footer .= ' <a href="' . self::e($unsub) . '" style="color:#6b7280">' . self::e($this->t('mail_unsubscribe')) . '</a>';
            $headers[] = 'List-Unsubscribe: <' . $unsub . '>';
            $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }
        $body .= '<p style="font-size:12px;line-height:1.5;color:#6b7280;margin:22px 0 0;padding-top:14px;border-top:1px solid #e5e7eb">' . $footer . '</p>';

        $subject = trim((string) ($campaign['subject'] ?? ''));
        if ($subject === '') {
            $subject = $title;
        }

        try {
            return $this->mailer()->send($email, $this->subject($subject), $this->layout($subject, $body), $headers);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Тестовое письмо выпуска на адрес администратора (без ссылки отписки).
     *
     * @param array<string, mixed> $campaign
     */
    public function sendTest(array $campaign, string $to): bool
    {
        $to = trim($to);
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        return $this->sendCampaign($campaign, ['email' => $to, 'token' => '']);
    }

    /** Тема с префиксом из настроек плагина. */
    private function subject(string $subject): string
    {
        $prefix = trim((string) $this->setting('subject_prefix', ''));
        if ($prefix === '') {
            return $subject;
        }

        return mb_substr($prefix . ': ' . $subject, 0, 250);
    }

    private function setting(string $key, mixed $default): mixed
    {
        try {
            return PluginSettings::for(self::SLUG)->values()[$key] ?? $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    private function mailer(): Mailer
    {
        $mailer = ContainerFactory::getSingleton(Mailer::class);
        if (!$mailer instanceof Mailer) {
            throw new \RuntimeException('Mailer is not configured');
        }

        return $mailer;
    }

    private function siteName(): string
    {
        $name = trim((string) SettingsLocator::get()->value('site.name'));

        return $name !== '' ? $name : (Url::appHost() ?: 'Blog');
    }

    /** @param array<string, scalar> $params */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->pluginText(self::SLUG, $key, $params);
    }

    private function layout(string $title, string $content): string
    {
        return '<!doctype html><html><body style="margin:0;padding:24px;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.55;color:#111827">'
            . '<div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:8px;padding:28px 32px">'
            . $content
            . '</div></body></html>';
    }

    private function adminQuery(): EntryAdminQuery
    {
        return $this->entryAdminQuery ?? new EntryAdminQuery(Db::adapter());
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
