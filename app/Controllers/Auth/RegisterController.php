<?php

declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Services\Hooks\Hooks;
use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Models\HlebRequestAdapter;
use App\Models\Settings;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Auth\AccountMailer;
use App\Services\Auth\Requests\RegisterRequest;
use App\Services\Security\Captcha;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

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
        return (bool) Settings::get('site.registration_enabled', true);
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
            'hide_sidebar' => true,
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

        $form = RegisterRequest::fromRequest(new HlebRequestAdapter($this->request()), Captcha::fieldName());

        // Не больше 5 регистраций с одного адреса за час.
        if (!Throttle::attempt('register:' . Throttle::ip(), 5, 3600)) {
            $this->backWithError('form', $this->t('auth.too_many_register'), '/register');
        }

        if (($error = $form->firstError()) !== null) {
            $this->backWithError($error['field'], $error['message'], '/register');
        }

        if (UserQuery::findByEmail($form->email()) !== null) {
            $this->backWithError('email', $this->t('auth.email_exists'), '/register');
        }

        $pluginErrors = $this->container->hooks()->applyFilters(Hooks::FILTER_AUTH_REGISTER_ERRORS, [], $this->request());
        if (is_array($pluginErrors) && $pluginErrors !== []) {
            $this->backWithError('form', implode(' ', array_map('strval', $pluginErrors)), '/register');
        }

        $id = User::create([
            'username' => $form->username(),
            'email' => $form->email(),
            'password' => password_hash($form->password(), PASSWORD_DEFAULT),
            'role' => 'user',
            'is_active' => 1,
        ]);

        $token = User::issueEmailVerification($id);
        (new AccountMailer())->sendVerification($id, $form->email(), $form->username(), $token);

        $this->container->hooks()->doAction(Hooks::AUTH_REGISTER_SAVED, $id, $this->request());

        $this->service()->login(['id' => $id, 'username' => $form->username(), 'role' => 'user']);

        $this->container->hooks()->doAction(Hooks::USER_REGISTERED, $id, $form->email(), $form->username());

        Session::setFlash('account_success', $this->t('auth.verify_sent'));

        Redirect::to('/account');
    }

    /**
     * Подтверждение email по ссылке из письма (GET).
     */
    public function verifyEmail(int $id, string $token): void
    {
        $user = UserQuery::findById($id);
        if ($user === null) {
            $this->backWithError('account_error', $this->t('auth.verify_invalid'), '/login');
        }

        if (User::isEmailVerified($user)) {
            Session::setFlash('account_success', $this->t('auth.verify_already'));
            Redirect::to($this->service()->check() ? '/account' : '/login');
        }

        if (User::verifyEmailToken($id, $token)) {
            Session::setFlash('account_success', $this->t('auth.verify_done'));
        } else {
            Session::setFlash('account_error', $this->t('auth.verify_invalid'));
        }

        Redirect::to($this->service()->check() ? '/account' : '/login');
    }

    /** Отправить письмо подтверждения повторно (POST). */
    public function resendVerification(): void
    {
        $user = $this->requireUser();
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        if (!Throttle::attempt('verify:' . Throttle::ip(), 5, 3600)) {
            $this->backWithError('account_error', $this->t('auth.too_many_attempts'), '/account');
        }

        if (User::isEmailVerified($user)) {
            $this->backWithError('account_error', $this->t('auth.verify_already'), '/account');
        }

        $token = User::issueEmailVerification((int) $user['id']);
        (new AccountMailer())->sendVerification((int) $user['id'], (string) $user['email'], (string) $user['username'], $token);
        Session::setFlash('account_success', $this->t('auth.verify_sent'));
        Redirect::to('/account');
    }
}
