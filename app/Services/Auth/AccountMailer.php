<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Services\Http\Url;
use App\Services\I18n\TranslatorService;
use App\Services\Mail\Mailer;

/**
 * Письма об аккаунте: подтверждение email и уведомление о смене адреса.
 *
 * Ошибки отправки проглатываются: письмо не должно ломать регистрацию,
 * сохранение профиля или повторную отправку подтверждения.
 */
final class AccountMailer
{
    public function __construct(
        private readonly Mailer $mailer,
    ) {
    }

    /** Письмо со ссылкой подтверждения email. */
    public function sendVerification(int $id, string $email, string $username, string $token): void
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !$this->mailer->configured()) {
            return;
        }

        try {
            $link = route_absolute('verify.email', ['id' => $id, 'token' => $token]);
            $name = self::escape($username);
            $linkHtml = '<a href="' . self::escape($link) . '">'
                . self::escape($this->t('auth.verify_mail_button'))
                . '</a>';
            $body = $this->t('auth.verify_mail_intro', ['name' => $name]) . '<p>' . $linkHtml . '</p>';

            $this->mailer->send($email, $this->t('auth.verify_mail_subject'), $body);
        } catch (\Throwable) {
            // Письмо не должно мешать регистрации или смене профиля.
        }
    }

    /** Письмо на старый адрес: email аккаунта изменён. */
    public function sendEmailChanged(string $oldEmail, string $username, string $newEmail): void
    {
        if (!filter_var($oldEmail, FILTER_VALIDATE_EMAIL) || !$this->mailer->configured()) {
            return;
        }

        try {
            $name = self::escape($username);
            $new = self::escape($newEmail);
            $body = $this->t('auth.email_changed_intro', ['name' => $name, 'email' => $new])
                . '<p>' . $this->t('auth.email_changed_note') . '</p>';

            $this->mailer->send($oldEmail, $this->t('auth.email_changed_subject'), $body);
        } catch (\Throwable) {
            // Уведомление не должно мешать сохранению профиля.
        }
    }

    /** @param array<string, scalar> $params */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
