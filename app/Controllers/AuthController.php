<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Comment;
use App\Models\Media;
use App\Models\Settings;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Auth\AuthService;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentPolicy;
use App\Services\Http\Url;
use App\Services\I18n\TranslatorService;
use App\Services\Images\ImageProcessor;
use App\Services\Security\Audit;
use App\Services\Mail\Mailer;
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

        if (UserQuery::findByEmail($email) !== null) {
            $this->backWithError('email', $this->t('auth.email_exists'), '/register');
        }

        $id = User::create([
            'username' => $username,
            'email' => $email,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'role' => 'user',
            'is_active' => 1,
        ]);

        $token = User::issueEmailVerification($id);
        $this->sendVerificationEmail($id, $email, $username, $token);

        $this->service()->login(['id' => $id, 'username' => $username, 'role' => 'user']);
        Session::setFlash('account_success', $this->t('auth.verify_sent'));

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
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.account'),
            'user' => $user,
            'email_verified' => User::isEmailVerified($user),
            'avatar_path' => UserQuery::avatarPath((int) $user['id']),
            'csrf' => Csrf::token(),
            'totp_enabled' => User::totpEnabled($user),
            'totp_available' => $this->totpAvailable($user),
            'totp_recommended' => $auth->totpRecommended($user),
            'show_author_page' => User::showAuthorPage($user),
        ]);
    }

    /**
     * Сохранить видимость страницы автора (POST).
     */
    public function authorPageUpdate(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        $show = trim((string) $this->request()->post('show_author_page')->asString()) === '1';
        User::setShowAuthorPage((int) $user['id'], $show);
        Audit::log('auth.author_page', 'user', (int) $user['id'], ['show' => $show]);
        Session::setFlash('account_success', $this->t('auth.author_page_saved'));

        Redirect::to('/account');
    }

    /**
     * Подготовить включение 2FA: сгенерировать секрет и recovery-коды.
     * Секрет и коды держим в сессии до подтверждения.
     */
    public function twoFactorSetup(): string
    {
        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        if (!$this->totpAvailable($user)) {
            Redirect::to('/account');
        }

        $secret = \App\Services\Security\Totp::generateSecret();
        $recovery = \App\Services\Security\Totp::generateRecoveryCodes();

        Session::set('totp_setup_secret', $secret);
        Session::set('totp_setup_recovery', array_column($recovery, 'plain'));

        $siteName = (string) Settings::value('site.name');
        $label = (string) ($user['username'] ?? 'admin');

        return $this->container->viewFinder()->render('auth/totp-setup', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.two_factor'),
            'csrf' => Csrf::token(),
            'secret' => $secret,
            'otpauth' => \App\Services\Security\Totp::otpauthUri($label, $siteName, $secret),
            'recovery' => array_column($recovery, 'plain'),
            'error' => Session::getFlash('form'),
        ]);
    }

    /**
     * Подтвердить включение 2FA: проверить код, сохранить секрет и recovery.
     */
    public function twoFactorConfirm(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('form', $this->t('error.session_expired'), '/account');
        }

        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        $secret = (string) Session::get('totp_setup_secret');
        $recoveryPlain = Session::get('totp_setup_recovery');
        $code = trim((string) $this->request()->post('code')->asString());

        if ($secret === '' || !is_array($recoveryPlain) || $recoveryPlain === []) {
            Redirect::to('/account');
        }

        if (!\App\Services\Security\Totp::verify($secret, $code)) {
            $this->backWithError('form', $this->t('auth.totp_invalid'), '/account/totp/setup');
        }

        // Сохраняем только хеши recovery-кодов.
        $hashes = array_map(static fn (string $plain): string => hash('sha256', strtoupper($plain)), $recoveryPlain);

        User::enableTotp((int) $user['id'], $secret, $hashes);

        Session::set('totp_setup_secret', null);
        Session::set('totp_setup_recovery', null);
        Audit::log('auth.totp_enabled', 'user', (int) $user['id']);
        Session::setFlash('form_success', $this->t('auth.totp_enabled_ok'));

        Redirect::to('/account');
    }

    /**
     * Отключить 2FA.
     *
     * Требуется код из приложения (или recovery-код): иначе захваченная
     * сессия могла бы снять защиту одним запросом. Для ролей с обязательной
     * 2FA отключение разрешено — это путь восстановления при потере
     * устройства, но админка снова потребует настроить 2FA.
     */
    public function twoFactorDisable(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        if (!User::totpEnabled($user)) {
            Redirect::to('/account');
        }

        $code = trim((string) $this->request()->post('code')->asString());
        $secret = User::totpSecret($user);
        $recovery = User::totpRecovery($user);

        $confirmed = false;

        if ($secret !== null && \App\Services\Security\Totp::verify($secret, $code)) {
            $confirmed = true;
        } elseif ($recovery !== []) {
            [$left, $ok] = \App\Services\Security\Totp::verifyAndConsumeRecovery($recovery, $code);
            if ($ok) {
                // Использованный recovery-код вычёркиваем даже при отключении.
                User::setTotpRecovery((int) $user['id'], $left);
                $confirmed = true;
            }
        }

        if (!$confirmed) {
            $this->backWithError('account_error', $this->t('auth.totp_invalid'), '/account');
        }

        User::disableTotp((int) $user['id']);
        Audit::log('auth.totp_disabled', 'user', (int) $user['id']);
        Session::setFlash('form_success', $this->t('auth.totp_disabled_ok'));

        Redirect::to('/account');
    }

    /**
     * Можно ли пользователю включать 2FA: роль в allowed или required.
     *
     * @param array<string, mixed> $user
     */
    private function totpAvailable(array $user): bool
    {
        if (in_array(User::role($user), $this->allowedTotpRoles(), true)) {
            return true;
        }

        return in_array(User::role($user), $this->requiredTotpRoles(), true);
    }    /** @return array<int, string> */
    private function requiredTotpRoles(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) Settings::value('auth.totp_required_roles')))));
    }

    /**
     * Роли, для которых доступно включение 2FA (из настроек админки).
     *
     * @return array<int, string>
     */
    private function allowedTotpRoles(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) Settings::value('auth.totp_allowed_roles')))));
    }

    /**
     * Обновление имени и email из личного кабинета (POST).
     */
    public function profileUpdate(): void
    {
        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        // Проверка текущего пароля при смене email — не даём увести вход.
        if (!Throttle::attempt('profile:' . Throttle::ip(), 10, 600)) {
            $this->backWithError('account_error', $this->t('auth.too_many_attempts'), '/account');
        }

        $username = trim((string) $this->request()->post('username')->asString());
        $email = trim((string) $this->request()->post('email')->asString());
        $current = (string) $this->request()->post('current_password')->asString();

        if (mb_strlen($username) < 3 || mb_strlen($username) > 50) {
            $this->backWithError('account_error', $this->t('auth.username_len'), '/account');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->backWithError('account_error', $this->t('error.invalid_email'), '/account');
        }

        $oldEmail = (string) ($user['email'] ?? '');
        $emailChanged = strcasecmp($email, $oldEmail) !== 0;

        if ($emailChanged) {
            if (!User::verifyPassword($user, $current)) {
                $this->backWithError('account_error', $this->t('auth.current_password_wrong'), '/account');
            }

            if (UserQuery::emailExists($email, (int) $user['id'])) {
                $this->backWithError('account_error', $this->t('auth.email_exists'), '/account');
            }
        }

        User::updateProfile((int) $user['id'], $username, $email);
        User::setNotifyReplies((int) $user['id'], $this->request()->post('notify_replies')->asString() === '1');

        if ($emailChanged) {
            User::resetEmailVerification((int) $user['id']);
            $verifyToken = User::issueEmailVerification((int) $user['id']);
            $this->sendVerificationEmail((int) $user['id'], $email, $username, $verifyToken);
            $this->sendEmailChangedNotice($oldEmail, $username, $email);
        }
        Audit::log('user.profile', 'user', (int) $user['id'], ['email_changed' => $emailChanged]);

        Session::set('user_name', $username);
        Session::setFlash('account_success', $this->t('auth.profile_saved'));
        Redirect::to('/account');
    }

    /**
     * Смена пароля из личного кабинета (POST).
     */
    public function passwordUpdate(): void
    {
        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        if (!Throttle::attempt('password:' . Throttle::ip(), 5, 600)) {
            $this->backWithError('account_error', $this->t('auth.too_many_attempts'), '/account');
        }

        $current = (string) $this->request()->post('current_password')->asString();
        $new = (string) $this->request()->post('password')->asString();
        $confirm = (string) $this->request()->post('password_confirmation')->asString();

        if (!User::verifyPassword($user, $current)) {
            $this->backWithError('account_error', $this->t('auth.current_password_wrong'), '/account');
        }

        $problem = PasswordPolicy::check($new, (string) ($user['email'] ?? ''), (string) ($user['username'] ?? ''));
        if ($problem !== null) {
            $this->backWithError('account_error', $problem, '/account');
        }

        if ($new !== $confirm) {
            $this->backWithError('account_error', $this->t('auth.password_mismatch'), '/account');
        }

        User::setPassword((int) $user['id'], $new);
        Audit::log('user.password', 'user', (int) $user['id']);
        Session::setFlash('account_success', $this->t('auth.password_changed'));
        Redirect::to('/account');
    }

    /** Период, в течение которого автор может править свой комментарий. */
    private const COMMENT_EDIT_MINUTES = CommentPolicy::EDIT_MINUTES;

    /**
     * Мои комментарии: список, правка и удаление своих записей.
     */
    public function accountComments(): string
    {
        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $limit = 20;
        $offset = ($page - 1) * $limit;
        $total = Comment::countForUser((int) $user['id']);

        return $this->container->viewFinder()->render('auth/comments', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.comments_title'),
            'user' => $user,
            'comments' => Comment::forUser((int) $user['id'], $limit, $offset),
            'total' => $total,
            'page' => $page,
            'last_page' => max(1, (int) ceil($total / $limit)),
            'csrf' => Csrf::token(),
            'now' => time(),
            'edit_window' => self::COMMENT_EDIT_MINUTES * 60,
        ]);
    }

    /** Изменить текст своего комментария (POST). */
    public function commentEdit(int $id): void
    {
        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account/comments');
        }

        $comment = Comment::findOwned($id, (int) $user['id']);
        if ($comment === null) {
            $this->backWithError('account_error', $this->t('auth.comment_not_found'), '/account/comments');
        }

        if (!$this->commentWithinWindow($comment)) {
            $this->backWithError('account_error', $this->t('auth.comment_edit_expired'), '/account/comments');
        }

        $result = (new CommentActions(new CommentPolicy($user)))->edit(
            $comment,
            (string) $this->request()->post('content')->asString(),
            Settings::number('comments.min_length', 1, 500)
        );

        if ($result['status'] === 'error') {
            $this->backWithError('account_error', $this->t((string) $result['error']), '/account/comments');
        }

        Session::setFlash('account_success', $this->t('auth.comment_updated'));
        Redirect::to('/account/comments');
    }

    /** Удалить свой комментарий (POST). */
    public function commentDelete(int $id): void
    {
        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account/comments');
        }

        $comment = Comment::findOwned($id, (int) $user['id']);
        if ($comment === null) {
            $this->backWithError('account_error', $this->t('auth.comment_not_found'), '/account/comments');
        }

        if (!$this->commentWithinWindow($comment)) {
            $this->backWithError('account_error', $this->t('auth.comment_edit_expired'), '/account/comments');
        }

        $result = (new CommentActions(new CommentPolicy($user)))->delete($comment);

        if ($result['status'] === 'error') {
            $this->backWithError('account_error', $this->t((string) $result['error']), '/account/comments');
        }

        Session::setFlash('account_success', $this->t('auth.comment_deleted'));
        Redirect::to('/account/comments');
    }

    /** Можно ли ещё править комментарий по времени создания.
     * @param array<string, mixed> $comment */
    private function commentWithinWindow(array $comment): bool
    {
        $created = strtotime((string) ($comment['created_at'] ?? ''));
        if ($created === false) {
            return false;
        }

        return $created + self::COMMENT_EDIT_MINUTES * 60 >= time();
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
        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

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
        $this->sendVerificationEmail((int) $user['id'], (string) $user['email'], (string) $user['username'], $token);
        Session::setFlash('account_success', $this->t('auth.verify_sent'));
        Redirect::to('/account');
    }

    /** Загрузить аватар из профиля (POST, multipart). */
    public function avatarUpload(): void
    {
        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        $file = $_FILES['avatar'] ?? null;
        if (!is_array($file)) {
            $this->backWithError('account_error', $this->t('auth.avatar_missing'), '/account');
        }

        $image = null;

        try {
            $image = (new ImageProcessor())->storeAvatar($file, (int) $user['id']);
        } catch (\Throwable $e) {
            $this->backWithError('account_error', $e->getMessage(), '/account');
            return;
        }


        $mediaId = Media::create([
            'disk' => 'local',
            'purpose' => 'avatar',
            'user_id' => (int) $user['id'],
            'path' => $image['path'],
            'mime' => $image['mime'],
            'width' => $image['width'],
            'height' => $image['height'],
            'bytes' => $image['bytes'],
        ]);

        $previousAvatar = (int) ($user['avatar_id'] ?? 0);
        User::setAvatar((int) $user['id'], $mediaId);

        if ($previousAvatar > 0 && $previousAvatar !== $mediaId) {
            $this->deleteAvatarMedia($previousAvatar);
        }
        $this->container->hooks()->doAction('media.uploaded', $mediaId, $image);
        Audit::log('user.avatar', 'user', (int) $user['id'], ['media_id' => $mediaId]);
        Session::setFlash('account_success', $this->t('auth.avatar_saved'));
        Redirect::to('/account');
    }

    /** Снять аватар (POST). */
    public function avatarRemove(): void
    {
        $auth = $this->service();
        $user = $auth->check() ? $auth->user() : null;
        if ($user === null) {
            Redirect::to('/login');
        }

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        $previousAvatar = (int) ($user['avatar_id'] ?? 0);
        User::setAvatar((int) $user['id'], null);

        if ($previousAvatar > 0) {
            $this->deleteAvatarMedia($previousAvatar);
        }

        Audit::log('user.avatar_removed', 'user', (int) $user['id']);
        Session::setFlash('account_success', $this->t('auth.avatar_removed'));
        Redirect::to('/account');
    }

    /** Письмо на старый адрес: email аккаунта изменён. */
    private function sendEmailChangedNotice(string $oldEmail, string $username, string $newEmail): void
    {
        if (!filter_var($oldEmail, FILTER_VALIDATE_EMAIL) || !Mailer::configured()) {
            return;
        }

        try {
            $name = htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $new = htmlspecialchars($newEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $body = $this->t('auth.email_changed_intro', ['name' => $name, 'email' => $new])
                . '<p>' . $this->t('auth.email_changed_note') . '</p>';

            Mailer::send($oldEmail, $this->t('auth.email_changed_subject'), $body);
        } catch (\Throwable) {
            // Уведомление не должно мешать сохранению профиля.
        }
    }

    /** Удалить медиафайл аватара, если он больше нигде не используется. */
    private function deleteAvatarMedia(int $mediaId): void
    {
        $item = Media::find($mediaId);
        if ($item === null) {
            return;
        }

        $path = (string) ($item['path'] ?? '');
        if (Media::usedInPosts($mediaId, $path) > 0) {
            return;
        }

        ImageProcessor::deleteFiles($path);
        Media::delete($mediaId);
    }

    /** Письмо со ссылкой подтверждения email. */
    private function sendVerificationEmail(int $id, string $email, string $username, string $token): void
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !Mailer::configured()) {
            return;
        }

        try {
            $link = Url::absolute('/verify-email/' . $id . '/' . $token);
            $name = htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $linkHtml = '<a href="' . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . htmlspecialchars($this->t('auth.verify_mail_button'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</a>';
            $body = $this->t('auth.verify_mail_intro', ['name' => $name]) . '<p>' . $linkHtml . '</p>';

            Mailer::send($email, $this->t('auth.verify_mail_subject'), $body);
        } catch (\Throwable) {
            // Письмо не должно мешать регистрации или смене профиля.
        }
    }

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

        $password = (string) $this->request()->post('password')->asString();
        $confirm = (string) $this->request()->post('password_confirmation')->asString();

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

    /**
     * Редирект назад с флеш-ошибкой.
     */
    private function backWithError(string $key, string $message, string $to = '/'): void
    {
        Session::setFlash($key, $message);
        Redirect::to($to);
    }
}