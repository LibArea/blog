<?php

declare(strict_types=1);

namespace Plugins\Newsletter;

use App\Services\I18n\TranslatorService;
use App\Services\Plugins\PluginController;
use App\Services\Security\Throttle;

/**
 * Публичные действия рассылки: подписка, подтверждение, отписка.
 *
 * Страница /subscribe кэшируется, поэтому состояние после редиректа
 * передаётся query-параметром newsletter (такие адреса в кэш не попадают).
 */
final class SubscribeController extends PluginController
{
    protected function pluginSlug(): string
    {
        return 'newsletter';
    }

    /** POST /newsletter/subscribe — принять e-mail и отправить письмо подтверждения. */
    public function subscribe(): string
    {
        $email = trim((string) ($this->request()->post('email')->asString() ?? ''));
        $honeypot = trim((string) ($this->request()->post('website')->asString() ?? ''));

        // Ловушка для ботов: при заполненном поле просто показываем «отправлено».
        if ($honeypot !== '') {
            $this->redirect('/subscribe?newsletter=sent');

            return '';
        }

        $ipKey = 'newsletter:sub:ip:' . Throttle::ip();
        $mailKey = 'newsletter:sub:mail:' . sha1(strtolower($email));
        if (!$this->container->throttle()->attempt($ipKey, 10, 600) || ($email !== '' && !$this->container->throttle()->attempt($mailKey, 3, 600))) {
            $this->redirect('/subscribe?newsletter=wait');

            return '';
        }

        $locale = null;
        try {
            $locale = TranslatorService::instance()->locale();
        } catch (\Throwable) {
            $locale = null;
        }

        $result = (new NewsletterService())->subscribe($email, $locale, 'subscribe-page');
        if (!$result['ok']) {
            $this->redirect('/subscribe?newsletter=invalid');

            return '';
        }

        $subscriber = $result['subscriber'];
        if (($result['state'] ?? '') === 'pending' && is_array($subscriber)) {
            (new NewsletterMailer())->sendConfirmation($subscriber);
        }

        $this->redirect('/subscribe?newsletter=sent');

        return '';
    }

    /** GET /newsletter/confirm?token=... — подтвердить подписку. */
    public function confirm(): string
    {
        $token = trim((string) ($this->request()->get('token')?->asString() ?? ''));
        $email = $token !== '' ? (new NewsletterService())->confirm($token) : null;

        $this->redirect('/subscribe?newsletter=' . ($email !== null ? 'confirmed' : 'invalid'));

        return '';
    }

    /** GET /newsletter/unsubscribe?token=... — отписка по ссылке из письма. */
    public function unsubscribe(): string
    {
        $token = trim((string) ($this->request()->get('token')?->asString() ?? ''));
        $email = $token !== '' ? (new NewsletterService())->unsubscribe($token) : null;

        $this->redirect('/subscribe?newsletter=' . ($email !== null ? 'unsubscribed' : 'invalid'));

        return '';
    }

    /** POST /newsletter/unsubscribe — one-click отписка почтового клиента (RFC 8058). */
    public function unsubscribePost(): string
    {
        $token = trim((string) ($this->request()->get('token')?->asString() ?? ''));
        if ($token === '') {
            $token = trim((string) ($this->request()->post('token')->asString() ?? ''));
        }

        if ($token !== '') {
            (new NewsletterService())->unsubscribe($token);
        }

        return 'ok';
    }
}
