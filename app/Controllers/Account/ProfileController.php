<?php

declare(strict_types=1);

namespace App\Controllers\Account;

use App\Services\Hooks\Hooks;
use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Models\HlebRequestAdapter;
use App\Models\Media;
use App\Models\OAuthIdentity;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Auth\AccountMailer;
use App\Services\Auth\Requests\AccountRequest;
use App\Services\Auth\Requests\PasswordChangeRequest;
use App\Services\Images\ImageProcessor;
use App\Services\OAuth\OAuthRegistry;
use App\Services\Profile\ProfileFields;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Кабинет: профиль, пароль, аватар и видимость страницы автора.
 */
final class ProfileController extends Controller
{
    use AccountHelpers;
    use Translates;

    /**
     * Личный кабинет (только для авторизованных).
     */
    public function account(): string
    {
        $auth = $this->service();
        $user = $this->requireUser();

        return $this->container->viewFinder()->render('auth/account', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.account'),
            'user' => $user,
            'email_verified' => User::isEmailVerified($user),
            'avatar_path' => UserQuery::avatarPath((int) $user['id']),
            'csrf' => Csrf::token(),
            'totp_enabled' => User::totpEnabled($user),
            'totp_available' => $auth->totpAllowedFor($user),
            'totp_recommended' => $auth->totpRecommended($user),
            'notify_activity' => User::notifyActivity($user),
            'show_author_page' => User::showAuthorPage($user),
            'about' => User::about($user),
            'profile_fields' => ProfileFields::formFields((int) $user['id']),
            'oauth_linked' => $this->oauthLinked((int) $user['id']),
            'oauth_available' => $this->oauthAvailable((int) $user['id']),
        ]);
    }

    /** @return list<array{provider:string, label:string, email:string, created_at:mixed, last_login_at:mixed}> */
    private function oauthLinked(int $userId): array
    {
        $items = [];
        foreach (OAuthIdentity::allForUser($userId) as $row) {
            $providerId = (string) ($row['provider'] ?? '');
            $provider = OAuthRegistry::get($providerId);
            $items[] = [
                'provider' => $providerId,
                'label' => $provider !== null ? $this->t($provider->label()) : $providerId,
                'email' => (string) ($row['email'] ?? ''),
                'created_at' => $row['created_at'] ?? null,
                'last_login_at' => $row['last_login_at'] ?? null,
            ];
        }

        return $items;
    }

    /** @return list<array{id:string, label:string}> */
    private function oauthAvailable(int $userId): array
    {
        $linked = [];
        foreach (OAuthIdentity::allForUser($userId) as $row) {
            $linked[(string) ($row['provider'] ?? '')] = true;
        }

        $items = [];
        foreach (OAuthRegistry::enabled() as $provider) {
            if (isset($linked[$provider->id()])) {
                continue;
            }
            $items[] = ['id' => $provider->id(), 'label' => $this->t($provider->label())];
        }

        return $items;
    }

    /** Отвязать внешний аккаунт от текущего пользователя (POST). */
    public function oauthUnlink(string $provider): void
    {
        $user = $this->requireUser();
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        $removed = OAuthIdentity::unlink((int) $user['id'], $provider);
        if ($removed > 0) {
            Audit::log('auth.oauth_unlink', 'user', (int) $user['id'], ['provider' => $provider]);
            Session::setFlash('account_success', $this->t('oauth.unlinked'));
        } else {
            Session::setFlash('account_error', $this->t('oauth.error_not_linked'));
        }

        Redirect::to('/account');
    }

    /**
     * Сохранить видимость страницы автора (POST).
     */
    public function authorPageUpdate(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        $user = $this->requireUser();
        $show = trim((string) $this->request()->post('show_author_page')->asString()) === '1';
        User::setShowAuthorPage((int) $user['id'], $show);
        Audit::log('auth.author_page', 'user', (int) $user['id'], ['show' => $show]);
        Session::setFlash('account_success', $this->t('auth.author_page_saved'));

        Redirect::to('/account');
    }

    /**
     * Обновление имени и email из личного кабинета (POST).
     */
    public function profileUpdate(): void
    {
        $user = $this->requireUser();
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        // Проверка текущего пароля при смене email — не даём увести вход.
        if (!Throttle::attempt('profile:' . Throttle::ip(), 10, 600)) {
            $this->backWithError('account_error', $this->t('auth.too_many_attempts'), '/account');
        }

        $form = AccountRequest::fromRequest(new HlebRequestAdapter($this->request()));

        if (($error = $form->firstError()) !== null) {
            $this->backWithError('account_error', $error['message'], '/account');
        }

        $oldEmail = (string) ($user['email'] ?? '');
        $emailChanged = strcasecmp($form->email(), $oldEmail) !== 0;

        if ($emailChanged) {
            if (!User::verifyPassword($user, $form->currentPassword())) {
                $this->backWithError('account_error', $this->t('auth.current_password_wrong'), '/account');
            }

            if (UserQuery::emailExists($form->email(), (int) $user['id'])) {
                $this->backWithError('account_error', $this->t('auth.email_exists'), '/account');
            }
        }

        $profileInput = (array) ($_POST['profile'] ?? []);
        $profileErrors = ProfileFields::validate($profileInput);
        if ($profileErrors !== []) {
            $this->backWithError(
                'account_error',
                implode(' ', array_map(fn (string $key): string => $this->t($key), $profileErrors)),
                '/account'
            );
        }

        $pluginErrors = $this->container->hooks()->applyFilters(Hooks::FILTER_AUTH_PROFILE_ERRORS, [], $this->request(), $user);
        if (is_array($pluginErrors) && $pluginErrors !== []) {
            $this->backWithError('account_error', implode(' ', array_map('strval', $pluginErrors)), '/account');
        }

        User::updateProfile((int) $user['id'], $form->username(), $form->email());
        User::setNotifyReplies((int) $user['id'], $form->notifyReplies());
        User::setNotifyActivity((int) $user['id'], $form->notifyActivity());
        User::setAbout((int) $user['id'], (string) $this->request()->post('about')->asString());
        ProfileFields::save((int) $user['id'], $profileInput);

        if ($emailChanged) {
            User::resetEmailVerification((int) $user['id']);
            $verifyToken = User::issueEmailVerification((int) $user['id']);
            $mailer = new AccountMailer();
            $mailer->sendVerification((int) $user['id'], $form->email(), $form->username(), $verifyToken);
            $mailer->sendEmailChanged($oldEmail, $form->username(), $form->email());
        }
        $this->container->hooks()->doAction(Hooks::AUTH_PROFILE_SAVED, $user, $this->request());

        Audit::log('user.profile', 'user', (int) $user['id'], ['email_changed' => $emailChanged]);

        Session::set('user_name', $form->username());
        Session::setFlash('account_success', $this->t('auth.profile_saved'));
        Redirect::to('/account');
    }

    /**
     * Смена пароля из личного кабинета (POST).
     */
    public function passwordUpdate(): void
    {
        $user = $this->requireUser();
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        if (!Throttle::attempt('password:' . Throttle::ip(), 5, 600)) {
            $this->backWithError('account_error', $this->t('auth.too_many_attempts'), '/account');
        }

        $form = PasswordChangeRequest::fromRequest(new HlebRequestAdapter($this->request()));

        if (!User::verifyPassword($user, $form->current())) {
            $this->backWithError('account_error', $this->t('auth.current_password_wrong'), '/account');
        }

        if (($error = $form->firstError((string) ($user['email'] ?? ''), (string) ($user['username'] ?? ''))) !== null) {
            $this->backWithError('account_error', $error['message'], '/account');
        }

        User::setPassword((int) $user['id'], $form->password());
        $this->service()->rememberPasswordHash((int) $user['id']);
        Audit::log('user.password', 'user', (int) $user['id']);
        Session::setFlash('account_success', $this->t('auth.password_changed'));
        Redirect::to('/account');
    }

    /** Загрузить аватар из профиля (POST, multipart). */
    public function avatarUpload(): void
    {
        $user = $this->requireUser();
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account');
        }

        $file = $_FILES['avatar'] ?? null;
        if (!is_array($file)) {
            $this->backWithError('account_error', $this->t('auth.avatar_missing'), '/account');
        }

        try {
            $image = (new ImageProcessor())->storeAvatar($file, (int) $user['id']);
        } catch (\Throwable $e) {
            $this->backWithError('account_error', $e->getMessage(), '/account');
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
        $this->container->hooks()->doAction(Hooks::MEDIA_UPLOADED, $mediaId, $image);
        Audit::log('user.avatar', 'user', (int) $user['id'], ['media_id' => $mediaId]);
        Session::setFlash('account_success', $this->t('auth.avatar_saved'));
        Redirect::to('/account');
    }

    /** Снять аватар (POST). */
    public function avatarRemove(): void
    {
        $user = $this->requireUser();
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
}
