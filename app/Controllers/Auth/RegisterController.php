<?php

declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Services\Hooks\Hooks;
use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Models\HlebRequestAdapter;
use App\Services\Auth\AccountMailer;
use App\Services\Auth\Requests\RegisterRequest;
use App\Services\Security\Captcha;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;

/**
 * Регистрация и подтверждение email.
 */
final class RegisterController extends Controller
{
    use AccountHelpers;
    use Translates;

    /**
     * Включена ли регистрация пользователей.
     */
    private function registrationEnabled(): bool
    {
        return (bool) $this->container->typedSettings()->get('site.registration_enabled', true);
    }

    /**
     * Форма регистрации.
     */
    public function registerForm(): string
    {
        FrontSession::start();

        if (!$this->registrationEnabled()) {
            $this->container->appRedirect()->to(route('login'));
        }

        if ($this->service()->check()) {
            $this->container->appRedirect()->to(route('account.index'));
        }

        return $this->container->viewFinder()->render('auth/register', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.register'),
            'csrf' => Csrf::token(),
            'error' => $this->container->appSession()->getFlash('form'),
        ]);
    }

    /**
     * Обработка регистрации (POST).
     */
    public function register(): void
    {

        $captcha = $this->container->captcha();
        if ($captcha->enabledFor('register') && !$captcha->verify((string) $this->request()->post($captcha->fieldName())->asString())) {
            $this->backWithError('form', $this->t('error.not_robot'), route('register'));
        }

        $form = RegisterRequest::fromRequest(new HlebRequestAdapter($this->request()), $captcha->fieldName());

        // Не больше 5 регистраций с одного адреса за час.
        if (!$this->container->throttle()->attempt('register:' . Throttle::ip(), 5, 3600)) {
            $this->backWithError('form', $this->t('auth.too_many_register'), route('register'));
        }

        if (($error = $form->firstError()) !== null) {
            $this->backWithError($error['field'], $error['message'], route('register'));
        }

        if ($this->container->userQuery()->findByEmail($form->email()) !== null) {
            $this->backWithError('email', $this->t('auth.email_exists'), route('register'));
        }

        $pluginErrors = $this->container->hooks()->applyFilters(Hooks::FILTER_AUTH_REGISTER_ERRORS, [], $this->request());
        if (is_array($pluginErrors) && $pluginErrors !== []) {
            $this->backWithError('form', implode(' ', array_map('strval', $pluginErrors)), route('register'));
        }

        $id = $this->container->user()->create([
            'username' => $form->username(),
            'email' => $form->email(),
            'password' => password_hash($form->password(), PASSWORD_DEFAULT),
            'role' => 'user',
            'is_active' => 1,
        ]);

        $token = $this->container->user()->issueEmailVerification($id);
        $this->container->accountMailer()->sendVerification($id, $form->email(), $form->username(), $token);

        $this->container->hooks()->doAction(Hooks::AUTH_REGISTER_SAVED, $id, $this->request());

        $this->service()->login(['id' => $id, 'username' => $form->username(), 'role' => 'user']);

        $this->container->hooks()->doAction(Hooks::USER_REGISTERED, $id, $form->email(), $form->username());

        $this->container->appSession()->setFlash('account_success', $this->t('auth.verify_sent'));

        $this->container->appRedirect()->to(route('account.index'));
    }

    /**
     * Подтверждение email по ссылке из письма (GET).
     */
    public function verifyEmail(int $id, string $token): void
    {
        $user = $this->container->userQuery()->findById($id);
        if ($user === null) {
            $this->backWithError('account_error', $this->t('auth.verify_invalid'), route('login'));
        }

        if ($this->container->user()->isEmailVerified($user)) {
            $this->container->appSession()->setFlash('account_success', $this->t('auth.verify_already'));
            $this->container->appRedirect()->to($this->service()->check() ? route('account.index') : route('login'));
        }

        if ($this->container->user()->verifyEmailToken($id, $token)) {
            $this->container->appSession()->setFlash('account_success', $this->t('auth.verify_done'));
        } else {
            $this->container->appSession()->setFlash('account_error', $this->t('auth.verify_invalid'));
        }

        $this->container->appRedirect()->to($this->service()->check() ? route('account.index') : route('login'));
    }

    /** Отправить письмо подтверждения повторно (POST). */
    public function resendVerification(): void
    {
        $user = $this->requireUser();

        if (!$this->container->throttle()->attempt('verify:' . Throttle::ip(), 5, 3600)) {
            $this->backWithError('account_error', $this->t('auth.too_many_attempts'), route('account.index'));
        }

        if ($this->container->user()->isEmailVerified($user)) {
            $this->backWithError('account_error', $this->t('auth.verify_already'), route('account.index'));
        }

        $token = $this->container->user()->issueEmailVerification((int) $user['id']);
        $this->container->accountMailer()->sendVerification((int) $user['id'], (string) $user['email'], (string) $user['username'], $token);
        $this->container->appSession()->setFlash('account_success', $this->t('auth.verify_sent'));
        $this->container->appRedirect()->to(route('account.index'));
    }
}
