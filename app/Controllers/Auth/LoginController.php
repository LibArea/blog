<?php

declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Models\HlebRequestAdapter;
use App\Services\Auth\AuthService;
use App\Services\Auth\Requests\LoginRequest;
use App\Services\Security\Captcha;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;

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
            $this->container->appRedirect()->to(route('homepage'));
        }

        return $this->container->viewFinder()->render('auth/login', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.login'),
            'csrf' => Csrf::token(),
            'error' => $this->container->appSession()->getFlash('form'),
            'success' => $this->container->appSession()->getFlash('form_success'),
        ]);
    }

    /**
     * Обработка формы входа (POST).
     */
    public function login(): void
    {

        $captcha = $this->container->captcha();
        $form = LoginRequest::fromRequest(new HlebRequestAdapter($this->request()), $captcha->fieldName());

        if (($error = $form->firstError()) !== null) {
            $this->backWithError($error['field'], $error['message'], route('login'));
        }

        if ($captcha->enabledFor('login') && !$captcha->verify($form->captchaToken())) {
            $this->backWithError('form', $this->t('error.not_robot'), route('login'));
        }

        // Не больше 10 попыток с адреса и отдельно по аккаунту:
        // распределённый перебор одного логина разными IP тоже ограничен.
        $throttleKey = 'login:' . Throttle::ip();
        $accountKey = 'login.account:' . hash('sha256', mb_strtolower($form->email()));
        $ipAllowed = $this->container->throttle()->attempt($throttleKey, 10, 600);
        $accountAllowed = $this->container->throttle()->attempt($accountKey, 10, 900);
        if (!$ipAllowed || !$accountAllowed) {
            $this->backWithError('form', $this->t('auth.too_many_login'), route('login'));
        }

        $result = $this->service()->attempt($form->email(), $form->password(), $form->remember());

        if (!empty($result['need_2fa'])) {
            $this->container->throttle()->clear($throttleKey);
            $this->container->throttle()->clear($accountKey);
            $this->container->appRedirect()->to(route('login.2fa'));
        }

        if (!$result['ok']) {
            $this->backWithError('form', $result['error'] ?? $this->t('auth.login_failed'), route('login'));
        }

        $this->container->throttle()->clear($throttleKey);
        $this->container->throttle()->clear($accountKey);

        $this->container->appRedirect()->to(route('account.index'));
    }

    /**
     * Второй шаг входа: ввод TOTP-кода.
     */
    public function twoFactorForm(): string
    {
        FrontSession::start();

        if (!$this->service()->hasPendingTwoFactor()) {
            $this->container->appRedirect()->to(route('login'));
        }

        return $this->container->viewFinder()->render('auth/two-factor', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.two_factor'),
            'csrf' => Csrf::token(),
            'error' => $this->container->appSession()->getFlash('form'),
        ]);
    }

    /**
     * Проверка TOTP-кода второго шага (POST).
     */
    public function twoFactor(): void
    {

        if (!$this->service()->hasPendingTwoFactor()) {
            $this->container->appRedirect()->to(route('login'));
        }

        $code = trim((string) $this->request()->post('code')->asString());

        // Ограничение попыток ввода кода: по IP и отдельно по аккаунту.
        $ipKey = '2fa:' . Throttle::ip();
        $pendingId = (int) $this->container->appSession()->get(AuthService::SESSION_PENDING_2FA);
        $accountKey = '2fa.account:' . $pendingId;
        $ipAllowed = $this->container->throttle()->attempt($ipKey, 5, 300);
        $accountAllowed = $this->container->throttle()->attempt($accountKey, 5, 900);
        if (!$ipAllowed || !$accountAllowed) {
            $this->backWithError('form', $this->t('auth.too_many_login'), route('login.2fa'));
        }

        $result = $this->service()->completeTwoFactor($code);

        if (!$result['ok']) {
            $this->backWithError('form', $result['error'] ?? $this->t('auth.login_failed'), route('login.2fa'));
        }

        $this->container->throttle()->clear($ipKey);
        $this->container->throttle()->clear($accountKey);
        $this->container->appRedirect()->to(route('account.index'));
    }

    /**
     * Выход (POST, защищён CSRF).
     */
    public function logout(): void
    {

        $this->service()->logout();

        $this->container->appRedirect()->to(route('homepage'));
    }
}
