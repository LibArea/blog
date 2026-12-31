<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\ContactMessage;
use App\Services\Auth\AuthService;
use App\Controllers\Concerns\FiltersSeo;
use App\Controllers\Concerns\Translates;
use App\Services\Security\Captcha;
use App\Services\Security\SpamChecker;
use App\Services\Security\Throttle;
use Hleb\Base\Controller;

/**
 * Форма обратной связи.
 *
 * Сообщения сохраняются в базу и разбираются в админке; админам приходит
 * уведомление на сайте. Письма не отправляются — это осознанное решение.
 */final class ContactController extends Controller
{
    use FiltersSeo;
    use Translates;

    /** Количество сообщений, разрешённое с одного IP за окно. */
    private const RATE_LIMIT = 3;

    /** Окно лимита в секундах. */
    private const RATE_WINDOW = 3600;


    /**
     * Текст ошибки формы по коду из адреса.
     *
     * Ошибка передаётся в query-параметре, а не через flash: страница формы
     * кэшируется для гостей, и флеш-сообщение в кэш не попадает.
     */
    private function errorMessage(string $code): string
    {
        $key = match ($code) {
            'session' => 'error.session_expired',
            'too_many' => 'contact.too_many',
            'contacts' => 'contact.invalid_contacts',
            'short' => 'contact.too_short',
            'captcha' => 'contact.captcha_failed',
            default => '',
        };

        return $key === '' ? '' : $this->t($key);
    }

    /** Страница с формой. */
    public function show(): string
    {
        $auth = $this->container->auth();
        $user = $auth->check() ? $auth->user() : null;

        return $this->container->viewFinder()->render('blog/contact', [
            'title' => $this->t('contact.title'),
            'seo' => [
                'title' => $this->t('contact.title'),
                'description' => $this->seoDescription($this->t('contact.meta_description'), ['type' => 'contact']),
            ],
            'sent' => (string) $this->request()->get('sent')?->asString() === '1',
            'error' => $this->errorMessage((string) $this->request()->get('error')?->asString('')),
            'prefill_name' => (string) ($user['username'] ?? ''),
            'prefill_email' => (string) ($user['email'] ?? ''),
            'max_length' => ContactMessage::MAX_LENGTH,
        ]);
    }

    /** Отправка формы (POST). */
    public function submit(): void
    {
        $request = $this->request();


        $name = trim((string) $request->post('name')->asString());
        $email = trim((string) $request->post('email')->asString());
        $subject = trim((string) $request->post('subject')->asString());
        $text = trim((string) $request->post('message')->asString());
        $honeypot = trim((string) $request->post('website')->asString());

        $auth = $this->container->auth();
        $user = $auth->check() ? $auth->user() : null;

        // Ловушка для ботов: скрытое поле заполнено — «успешно» и ничего не сохраняем.
        if ($honeypot !== '') {
            $this->container->appRedirect()->to(content_route('contact') . '?sent=1');
        }

        if (!$this->container->throttle()->attempt('contact:' . Throttle::ip(), self::RATE_LIMIT, self::RATE_WINDOW)) {
            $this->container->appRedirect()->to(content_route('contact') . '?error=too_many');
        }

        if (mb_strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->container->appRedirect()->to(content_route('contact') . '?error=contacts');
        }

        if (mb_strlen($text) < ContactMessage::MIN_LENGTH) {
            $this->container->appRedirect()->to(content_route('contact') . '?error=short');
        }

        // Капча — как у комментариев: только для гостей, включённая в настройках
        // и настроенная целиком (провайдер и оба ключа).
        $captcha = $this->container->captcha();
        if ($user === null && $captcha->enabledFor('contact')
            && !$captcha->verify((string) $request->post($captcha->fieldName())->asString())) {
            $this->container->appRedirect()->to(content_route('contact') . '?error=captcha');
        }

        $started = $request->post('contact_started')->asPositiveInt();
        $spam = $this->container->spamChecker()->check([
            'content' => $subject . ' ' . $text,
            'is_guest' => $user === null,
            'seconds' => $started > 0 ? max(0, time() - $started) : null,
            'honeypot' => $honeypot,
            'links' => SpamChecker::linkCount($text),
        ]);

        if ($spam['verdict'] === SpamChecker::SPAM) {
            // Спам не сохраняем, но и не подсказываем боту, что его поймали.
            $this->container->appRedirect()->to(content_route('contact') . '?sent=1');
        }

        $id = $this->container->contactMessage()->create([
            'user_id' => $user['id'] ?? null,
            'name' => $name,
            'email' => $email,
            'subject' => $subject,
            'message' => $text,
            'ip_address' => (string) ($this->request()->server('REMOTE_ADDR') ?? ''),
            'user_agent' => (string) ($this->request()->server('HTTP_USER_AGENT') ?? ''),
        ]);

        $message = $this->container->contactMessage()->find($id);
        if ($message !== null) {
            $this->container->notify()->contactMessage($message);
        }

        $this->container->appRedirect()->to(content_route('contact') . '?sent=1');
    }
}
