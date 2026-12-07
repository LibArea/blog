<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\I18n\TranslatorService;
use App\Services\Security\Captcha;
use App\Services\Security\PasswordPolicy;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;
use App\Services\Security\Csrf;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

final class AuthController extends Controller
{
    /**
     * Для неавторизованных страниц.
     */
    private function service(): AuthService
    {
        return new AuthService();
    }

    /** Перевод строки интерфейса. */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }

    /**
     * Включена ли регистрация пользователей.
     */
    private function registrationEnabled(): bool
    {
        return (bool) \App\Models\Settings::get('site.registration_enabled', true);
    }

    /**
     * Форма входа.
     */
    public function loginForm(): string
    {
        FrontSession::start();

        if ($this->service()->check()) {
            Redirect::to('/');
        }

        return $this->container->viewFinder()->render('auth/login', [
            'title' => $this->t('auth.title.login'),
            'csrf' => Csrf::token(),
            'error' => Session::getFlash('form'),
            'success' => Session::getFlash('form_success'),
        ]);
    }

    /**
     * Обработка формы входа (POST).
     */
    public function login(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('form', $this->t('error.session_expired'), '/login');
        }

        $email = trim((string) $this->request()->post('email')->asString());
        $password = (string) $this->request()->post('password')->asString();

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->backWithError('email', $this->t('error.invalid_email'), '/login');
        }

        if (Captcha::enabledFor('login') && !Captcha::verify((string) $this->request()->post(Captcha::fieldName())->asString())) {
            $this->backWithError('form', $this->t('error.not_robot'), '/login');
        }

        // Не больше 10 попыток входа с одного адреса за 10 минут.
        $throttleKey = 'login:' . Throttle::ip();
        if (!Throttle::attempt($throttleKey, 10, 600)) {
            $this->backWithError('form', $this->t('auth.too_many_login'), '/login');
        }

        $result = $this->service()->attempt($email, $password);

        if (!$result['ok']) {
            $this->backWithError('form', $result['error'] ?? $this->t('auth.login_failed'), '/login');
        }

        Throttle::clear($throttleKey);

        Redirect::to('/account');
    }

    /**
     * Выход (POST, защищён CSRF).
     */
    public function logout(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('form', $this->t('error.session_expired'), '/login');
        }

        $this->service()->logout();

        Redirect::to('/');
    }

    /**
     * Форма регистрации.
     */
    public function registerForm(): string
    {
        FrontSession::start();

        if (!$this->registrationEnabled()) {
            Redirect::to('/login');
        }

        if ($this->service()->check()) {
            Redirect::to('/account');
        }

        return $this->container->viewFinder()->render('auth/register', [
            'title' => $this->t('auth.title.register'),
            'csrf' => Csrf::token(),
            'error' => Session::getFlash('form'),
        ]);
    }

    /**
     * Обработка регистрации (POST).
     */
    public function register(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('form', $this->t('error.session_expired'), '/register');
        }

        if (Captcha::enabledFor('register') && !Captcha::verify((string) $this->request()->post(Captcha::fieldName())->asString())) {
            $this->backWithError('form', $this->t('error.not_robot'), '/register');
        }

        $username = trim((string) $this->request()->post('username')->asString());
        $email = trim((string) $this->request()->post('email')->asString());
        $password = (string) $this->request()->post('password')->asString();
        $confirm = (string) $this->request()->post('password_confirmation')->asString();

        // Не больше 5 регистраций с одного адреса за час.
        if (!Throttle::attempt('register:' . Throttle::ip(), 5, 3600)) {
            $this->backWithError('form', $this->t('auth.too_many_register'), '/register');
        }

        if (mb_strlen($username) < 3 || mb_strlen($username) > 50) {
            $this->backWithError('username', $this->t('auth.username_len'), '/register');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->backWithError('email', $this->t('error.invalid_email'), '/register');
        }

        $problem = PasswordPolicy::check($password, $email, $username);
        if ($problem !== null) {
            $this->backWithError('password', $problem, '/register');
        }

        if ($password !== $confirm) {
            $this->backWithError('password', $this->t('auth.password_mismatch'), '/register');
        }

        if (User::findByEmail($email) !== null) {
            $this->backWithError('email', $this->t('auth.email_exists'), '/register');
        }

        $id = User::create([
            'username' => $username,
            'email' => $email,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'role' => 'user',
            'is_active' => 1,
        ]);

        $this->service()->login(['id' => $id, 'username' => $username, 'role' => 'user']);

        Redirect::to('/account');
    }

    /**
     * Личный кабинет (только для авторизованных).
     */
    public function account(): string
    {
        $auth = $this->service();

        if (!$auth->check()) {
            Redirect::to('/login');
        }

        $user = $auth->user();

        return $this->container->viewFinder()->render('auth/account', [
            'title' => $this->t('auth.title.account'),
            'user' => $user,
            'csrf' => Csrf::token(),
        ]);
    }

    /**
     * Форма «забыли пароль».
     */
    public function forgotForm(): string
    {
        FrontSession::start();

        return $this->container->viewFinder()->render('auth/forgot', [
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

        if (!\App\Services\Mail\Mailer::configured()) {
            $this->backWithError('form', $this->t('auth.mail_not_configured'), '/forgot');
        }

        $token = User::createPasswordReset($email);

        // Ответ одинаковый: наличие аккаунта не раскрываем.
        if ($token !== null) {
            $link = \App\Services\Http\Url::absolute('/reset/' . $token);
            $siteName = htmlspecialchars((string) \App\Models\Settings::value('site.name'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $siteHtml = '«' . $siteName . '»';
            $linkHtml = '<a href="' . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . htmlspecialchars($this->t('auth.reset_mail_link'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</a>';
            $body = $this->t('auth.reset_mail_intro', ['site' => $siteHtml])
                . '<p>' . $linkHtml . '</p><p>'
                . $this->t('auth.reset_mail_hint')
                . '</p>';

            \App\Services\Mail\Mailer::send($email, $this->t('auth.reset_mail_subject'), $body);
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
'title' => $this->t('auth.title.reset'),
                'csrf' => Csrf::token(),
                'token' => $token,
                'invalid' => true,
                'error' => null,
            ]);
        }

        return $this->container->viewFinder()->render('auth/reset', [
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

        $password = (string) $this->request()->post('password')->asString();
        $confirm = (string) $this->request()->post('password_confirmation')->asString();

        $problem = PasswordPolicy::check($password, (string) $email);
        if ($problem !== null) {
            $this->backWithError('form', $problem, '/reset/' . $token);
        }

        if ($password !== $confirm) {
            $this->backWithError('form', $this->t('auth.password_mismatch'), '/reset/' . $token);
        }

        $user = User::findByEmail((string) $email);
        if ($user === null) {
            $this->backWithError('form', $this->t('auth.user_not_found'), '/forgot');
        }

        User::setPassword((int) $user['id'], $password);
        User::clearPasswordResets((string) $email);
        User::setActive((int) $user['id'], true);

        Session::setFlash('form_success', $this->t('auth.password_updated'));
        Redirect::to('/login');
    }

    /**
     * Редирект назад с флеш-ошибкой.
     */
    private function backWithError(string $key, string $message, string $to = '/'): void
    {
        Session::setFlash($key, $message);
        Redirect::to($to);
    }
}