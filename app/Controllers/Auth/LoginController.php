<?php

declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Models\HlebRequestAdapter;
use App\Services\Auth\Requests\LoginRequest;
use App\Services\Security\Captcha;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Вход: форма, проверка учётных данных, второй шаг 2FA и выход.
 */
final class LoginController extends Controller
{
    use AccountHelpers;
    use Translates;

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
            'hide_sidebar' => true,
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

        $form = LoginRequest::fromRequest(new HlebRequestAdapter($this->request()), Captcha::fieldName());

        if (($error = $form->firstError()) !== null) {
            $this->backWithError($error['field'], $error['message'], '/login');
        }

        if (Captcha::enabledFor('login') && !Captcha::verify($form->captchaToken())) {
            $this->backWithError('form', $this->t('error.not_robot'), '/login');
        }

        // Не больше 10 попыток входа с одного адреса за 10 минут.
        $throttleKey = 'login:' . Throttle::ip();
        if (!Throttle::attempt($throttleKey, 10, 600)) {
            $this->backWithError('form', $this->t('auth.too_many_login'), '/login');
        }

        $result = $this->service()->attempt($form->email(), $form->password(), $form->remember());

        if (!empty($result['need_2fa'])) {
            Throttle::clear($throttleKey);
            Redirect::to('/login/2fa');
        }

        if (!$result['ok']) {
            $this->backWithError('form', $result['error'] ?? $this->t('auth.login_failed'), '/login');
        }

        Throttle::clear($throttleKey);

        Redirect::to('/account');
    }

    /**
     * Второй шаг входа: ввод TOTP-кода.
     */
    public function twoFactorForm(): string
    {
        FrontSession::start();

        if (!$this->service()->hasPendingTwoFactor()) {
            Redirect::to('/login');
        }

        return $this->container->viewFinder()->render('auth/two-factor', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.two_factor'),
            'csrf' => Csrf::token(),
            'error' => Session::getFlash('form'),
        ]);
    }

    /**
     * Проверка TOTP-кода второго шага (POST).
     */
    public function twoFactor(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('form', $this->t('error.session_expired'), '/login/2fa');
        }

        if (!$this->service()->hasPendingTwoFactor()) {
            Redirect::to('/login');
        }

        $code = trim((string) $this->request()->post('code')->asString());

        // Ограничение попыток ввода кода.
        if (!Throttle::attempt('2fa:' . Throttle::ip(), 5, 300)) {
            $this->backWithError('form', $this->t('auth.too_many_login'), '/login/2fa');
        }

        $result = $this->service()->completeTwoFactor($code);

        if (!$result['ok']) {
            $this->backWithError('form', $result['error'] ?? $this->t('auth.login_failed'), '/login/2fa');
        }

        Throttle::clear('2fa:' . Throttle::ip());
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
}
