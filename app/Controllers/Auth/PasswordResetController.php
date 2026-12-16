<?php

declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Models\Settings;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Auth\Requests\RawValue;
use App\Services\Http\Url;
use App\Services\Mail\Mailer;
use App\Services\Security\Csrf;
use App\Services\Security\PasswordPolicy;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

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
            'error' => Session::getFlash('form'),
            'success' => Session::getFlash('form_success'),
        ]);
    }

    /**
     * Отправка письма со ссылкой сброса (POST).
     */
    public function forgot(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('form', $this->t('error.session_expired'), '/forgot');
        }

        if (!Throttle::attempt('forgot:' . Throttle::ip(), 3, 3600)) {
            $this->backWithError('form', $this->t('auth.too_many_forgot'), '/forgot');
        }

        $email = trim((string) $this->request()->post('email')->asString());

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->backWithError('form', $this->t('error.invalid_email'), '/forgot');
        }

        if (!Mailer::configured()) {
            $this->backWithError('form', $this->t('auth.mail_not_configured'), '/forgot');
        }

        $token = User::createPasswordReset($email);

        // Ответ одинаковый: наличие аккаунта не раскрываем.
        if ($token !== null) {
            $link = Url::absoluteFromApp('/reset/' . $token);
            $siteName = htmlspecialchars((string) Settings::value('site.name'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $siteHtml = '«' . $siteName . '»';
            $linkHtml = '<a href="' . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . htmlspecialchars($this->t('auth.reset_mail_link'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</a>';
            $body = $this->t('auth.reset_mail_intro', ['site' => $siteHtml])
                . '<p>' . $linkHtml . '</p><p>'
                . $this->t('auth.reset_mail_hint')
                . '</p>';

            Mailer::send($email, $this->t('auth.reset_mail_subject'), $body);
        }

        Session::setFlash('form_success', $this->t('auth.reset_sent_hint'));
        Redirect::to('/forgot');
    }

    /**
     * Форма нового пароля по ссылке из письма.
     */
    public function resetForm(string $token): string
    {
        FrontSession::start();

        $email = User::checkPasswordReset($token);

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
            'error' => Session::getFlash('form'),
        ]);
    }

    /**
     * Установка нового пароля (POST).
     */
    public function reset(string $token): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('form', $this->t('error.session_expired'), '/reset/' . $token);
        }

        $email = User::checkPasswordReset($token);
        if ($email === null) {
            $this->backWithError('form', $this->t('auth.reset_invalid_link'), '/forgot');
        }

        $password = self::rawString($this->request()->post('password')->value());
        $confirm = self::rawString($this->request()->post('password_confirmation')->value());

        $problem = PasswordPolicy::check($password, (string) $email);
        if ($problem !== null) {
            $this->backWithError('form', $problem, '/reset/' . $token);
        }

        if ($password !== $confirm) {
            $this->backWithError('form', $this->t('auth.password_mismatch'), '/reset/' . $token);
        }

        $user = UserQuery::findByEmail((string) $email);
        if ($user === null) {
            $this->backWithError('form', $this->t('auth.user_not_found'), '/forgot');
        }

        User::setPassword((int) $user['id'], $password);
        User::clearPasswordResets((string) $email);
        User::setActive((int) $user['id'], true);

        Session::setFlash('form_success', $this->t('auth.password_updated'));
        Redirect::to('/login');
    }
}
