<?php

declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Services\Auth\Requests\RawValue;
use App\Services\Http\Url;
use App\Services\Mail\Mailer;
use App\Services\Security\Csrf;
use App\Services\Security\PasswordPolicy;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;

/**
 * Восстановление пароля: запрос ссылки и установка нового пароля.
 */
final class PasswordResetController extends Controller
{
    use AccountHelpers;
    use Translates;
    use RawValue;

    /**
     * Форма «забыли пароль».
     */
    public function forgotForm(): string
    {
        FrontSession::start();

        return $this->container->viewFinder()->render('auth/forgot', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.forgot'),
            'csrf' => Csrf::token(),
            'error' => $this->container->appSession()->getFlash('form'),
            'success' => $this->container->appSession()->getFlash('form_success'),
        ]);
    }

    /**
     * Отправка письма со ссылкой сброса (POST).
     */
    public function forgot(): void
    {

        if (!$this->container->throttle()->attempt('forgot:' . Throttle::ip(), 3, 3600)) {
            $this->backWithError('form', $this->t('auth.too_many_forgot'), route('forgot'));
        }

        $email = trim((string) $this->request()->post('email')->asString());

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->backWithError('form', $this->t('error.invalid_email'), route('forgot'));
        }

        $mailer = $this->container->mailer();
        if (!$mailer->configured()) {
            $this->backWithError('form', $this->t('auth.mail_not_configured'), route('forgot'));
        }

        $token = $this->container->user()->createPasswordReset($email);

        // Ответ одинаковый: наличие аккаунта не раскрываем.
        if ($token !== null) {
            $link = route_absolute('reset', ['token' => $token]);
            $siteName = htmlspecialchars((string) $this->container->typedSettings()->value('site.name'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $siteHtml = '«' . $siteName . '»';
            $linkHtml = '<a href="' . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . htmlspecialchars($this->t('auth.reset_mail_link'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</a>';
            $body = $this->t('auth.reset_mail_intro', ['site' => $siteHtml])
                . '<p>' . $linkHtml . '</p><p>'
                . $this->t('auth.reset_mail_hint')
                . '</p>';

            $mailer->send($email, $this->t('auth.reset_mail_subject'), $body);
        }

        $this->container->appSession()->setFlash('form_success', $this->t('auth.reset_sent_hint'));
        $this->container->appRedirect()->to(route('forgot'));
    }

    /**
     * Форма нового пароля по ссылке из письма.
     */
    public function resetForm(string $token): string
    {
        FrontSession::start();

        $email = $this->container->user()->checkPasswordReset($token);

        if ($email === null) {
            return $this->container->viewFinder()->render('auth/reset', [
                'hide_sidebar' => true,
                'title' => $this->t('auth.title.reset'),
                'csrf' => Csrf::token(),
                'token' => $token,
                'invalid' => true,
                'error' => null,
            ]);
        }

        return $this->container->viewFinder()->render('auth/reset', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.reset'),
            'csrf' => Csrf::token(),
            'token' => $token,
            'invalid' => false,
            'error' => $this->container->appSession()->getFlash('form'),
        ]);
    }

    /**
     * Установка нового пароля (POST).
     */
    public function reset(string $token): void
    {

        $email = $this->container->user()->checkPasswordReset($token);
        if ($email === null) {
            $this->backWithError('form', $this->t('auth.reset_invalid_link'), route('forgot'));
        }

        $password = self::rawString($this->request()->post('password')->value());
        $confirm = self::rawString($this->request()->post('password_confirmation')->value());

        $problem = PasswordPolicy::check($password, (string) $email);
        if ($problem !== null) {
            $this->backWithError('form', $problem, route('reset', ['token' => $token]));
        }

        if ($password !== $confirm) {
            $this->backWithError('form', $this->t('auth.password_mismatch'), route('reset', ['token' => $token]));
        }

        $user = $this->container->userQuery()->findByEmail((string) $email);
        if ($user === null) {
            $this->backWithError('form', $this->t('auth.user_not_found'), route('forgot'));
        }

        $this->container->user()->setPassword((int) $user['id'], $password);
        $this->container->user()->clearPasswordResets((string) $email);
        $this->container->user()->setActive((int) $user['id'], true);

        $this->container->appSession()->setFlash('form_success', $this->t('auth.password_updated'));
        $this->container->appRedirect()->to(route('login'));
    }
}
