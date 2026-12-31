<?php

declare(strict_types=1);

namespace App\Controllers\Account;

use App\Services\Hooks\Hooks;
use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Models\HlebRequestAdapter;
use App\Services\Auth\AccountMailer;
use App\Services\Auth\Requests\AccountRequest;
use App\Services\Auth\Requests\PasswordChangeRequest;
use App\Services\I18n\LocaleResolver;
use App\Services\I18n\Locales;
use App\Services\I18n\TranslatorService;
use App\Services\Images\ImageProcessor;
use App\Services\Images\UploadException;
use App\Services\OAuth\OAuthRegistry;
use App\Services\Profile\DonationUrl;
use App\Services\Profile\ProfileFields;
use App\Services\Security\Audit;
use App\Services\Settings\BlogMode;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use Hleb\Base\Controller;
use Hleb\Static\Cookies;
use Hleb\Static\Log;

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
            'wide_content' => true,
            'title' => $this->t('auth.title.account'),
            'user' => $user,
            'email_verified' => $this->container->user()->isEmailVerified($user),
            'avatar_path' => $this->container->userQuery()->avatarPath((int) $user['id']),
            'csrf' => Csrf::token(),
            'totp_enabled' => $this->container->user()->totpEnabled($user),
            'totp_available' => $auth->totpAllowedFor($user),
            'totp_recommended' => $auth->totpRecommended($user),
            'notify_activity' => $this->container->user()->notifyActivity($user),
            'show_author_page' => $this->container->user()->showAuthorPage($user),
            'about' => $this->container->user()->about($user),
            'is_collective' => BlogMode::isCollective(),
            'donate_url' => $this->container->user()->donateUrl($user),
            'profile_fields' => $this->container->profileFields()->formFields((int) $user['id']),
            'localeOptions' => Locales::options(),
            'oauth_linked' => $this->oauthLinked((int) $user['id']),
            'oauth_available' => $this->oauthAvailable((int) $user['id']),
        ]);
    }

    /** @return list<array{provider:string, label:string, email:string, created_at:mixed, last_login_at:mixed}> */
    private function oauthLinked(int $userId): array
    {
        $items = [];
        foreach ($this->container->oauthIdentity()->allForUser($userId) as $row) {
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
        foreach ($this->container->oauthIdentity()->allForUser($userId) as $row) {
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

        $removed = $this->container->oauthIdentity()->unlink((int) $user['id'], $provider);
        if ($removed > 0) {
            $this->container->auditService()->log('auth.oauth_unlink', 'user', (int) $user['id'], ['provider' => $provider]);
            $this->container->appSession()->setFlash('account_success', $this->t('oauth.unlinked'));
        } else {
            $this->container->appSession()->setFlash('account_error', $this->t('oauth.error_not_linked'));
        }

        $this->container->appRedirect()->to(route('account.index'));
    }

    /**
     * Сохранить видимость страницы автора (POST).
     */
    public function authorPageUpdate(): void
    {

        $user = $this->requireUser();
        $show = trim((string) $this->request()->post('show_author_page')->asString()) === '1';
        $this->container->user()->setShowAuthorPage((int) $user['id'], $show);
        $this->container->auditService()->log('auth.author_page', 'user', (int) $user['id'], ['show' => $show]);
        $this->container->appSession()->setFlash('account_success', $this->t('auth.author_page_saved'));

        $this->container->appRedirect()->to(route('account.index'));
    }

    /**
     * Обновление имени и email из личного кабинета (POST).
     */
    public function profileUpdate(): void
    {
        $user = $this->requireUser();

        // Проверка текущего пароля при смене email — не даём увести вход.
        if (!$this->container->throttle()->attempt('profile:' . Throttle::ip(), 10, 600)) {
            $this->backWithError('account_error', $this->t('auth.too_many_attempts'), route('account.index'));
        }

        $form = AccountRequest::fromRequest(new HlebRequestAdapter($this->request()));

        if (($error = $form->firstError()) !== null) {
            $this->backWithError('account_error', $error['message'], route('account.index'));
        }

        $isCollective = BlogMode::isCollective();
        $donateUrl = null;
        if ($isCollective) {
            $parsedDonateUrl = DonationUrl::validate((string) $this->request()->post('donate_url')->value());
            if (!$parsedDonateUrl['valid']) {
                $errorKey = ($parsedDonateUrl['error'] ?? '') === DonationUrl::ERROR_DOMAIN
                    ? 'auth.donate_url_domain_forbidden'
                    : 'auth.donate_url_invalid';
                $this->backWithError('account_error', $this->t($errorKey), route('account.index'));
            }
            $donateUrl = $parsedDonateUrl['value'];
        }

        $oldEmail = (string) ($user['email'] ?? '');
        $emailChanged = strcasecmp($form->email(), $oldEmail) !== 0;

        if ($emailChanged) {
            if (!$this->container->user()->verifyPassword($user, $form->currentPassword())) {
                $this->backWithError('account_error', $this->t('auth.current_password_wrong'), route('account.index'));
            }

            if ($this->container->userQuery()->emailExists($form->email(), (int) $user['id'])) {
                $this->backWithError('account_error', $this->t('auth.email_exists'), route('account.index'));
            }
        }

        $profileInput = (array) $this->request()->post('profile')->value();
        $profileErrors = ProfileFields::validate($profileInput);
        if ($profileErrors !== []) {
            $this->backWithError(
                'account_error',
                implode(' ', array_map(fn (string $key): string => $this->t($key), $profileErrors)),
                route('account.index')
            );
        }

        $pluginErrors = $this->container->hooks()->applyFilters(Hooks::FILTER_AUTH_PROFILE_ERRORS, [], $this->request(), $user);
        if (is_array($pluginErrors) && $pluginErrors !== []) {
            $this->backWithError('account_error', implode(' ', array_map('strval', $pluginErrors)), route('account.index'));
        }

        $this->container->user()->updateProfile((int) $user['id'], $form->username(), $form->email());
        $this->container->user()->setNotifyReplies((int) $user['id'], $form->notifyReplies());
        $this->container->user()->setNotifyActivity((int) $user['id'], $form->notifyActivity());
        $this->container->user()->setAbout((int) $user['id'], (string) $this->request()->post('about')->asString());
        if ($isCollective) {
            $this->container->user()->setDonateUrl((int) $user['id'], $donateUrl);
        }
        $this->container->profileFields()->save((int) $user['id'], $profileInput);

        $locale = Locales::canonical((string) $this->request()->post('locale')->asString());
        if ($locale !== null) {
            LocaleResolver::saveUserPreference((int) $user['id'], $locale);
            Cookies::set(
                Locales::cookieName(),
                $locale,
                ['path' => '/', 'httponly' => true, 'samesite' => 'Lax'],
            );
            TranslatorService::instance()->setLocale($locale);
        }

        if ($emailChanged) {
            $this->container->user()->resetEmailVerification((int) $user['id']);
            $verifyToken = $this->container->user()->issueEmailVerification((int) $user['id']);
            $mailer = $this->container->accountMailer();
            $mailer->sendVerification((int) $user['id'], $form->email(), $form->username(), $verifyToken);
            $mailer->sendEmailChanged($oldEmail, $form->username(), $form->email());
        }
        $this->container->hooks()->doAction(Hooks::AUTH_PROFILE_SAVED, $user, $this->request());

        $this->container->auditService()->log('user.profile', 'user', (int) $user['id'], ['email_changed' => $emailChanged]);

        $this->container->appSession()->set('user_name', $form->username());
        $this->container->appSession()->setFlash('account_success', $this->t('auth.profile_saved'));
        $this->container->appRedirect()->to(route('account.index'));
    }

    /**
     * Смена пароля из личного кабинета (POST).
     */
    public function passwordUpdate(): void
    {
        $user = $this->requireUser();

        if (!$this->container->throttle()->attempt('password:' . Throttle::ip(), 5, 600)) {
            $this->backWithError('account_error', $this->t('auth.too_many_attempts'), route('account.index'));
        }

        $form = PasswordChangeRequest::fromRequest(new HlebRequestAdapter($this->request()));

        if (!$this->container->user()->verifyPassword($user, $form->current())) {
            $this->backWithError('account_error', $this->t('auth.current_password_wrong'), route('account.index'));
        }

        if (($error = $form->firstError((string) ($user['email'] ?? ''), (string) ($user['username'] ?? ''))) !== null) {
            $this->backWithError('account_error', $error['message'], route('account.index'));
        }

        $this->container->user()->setPassword((int) $user['id'], $form->password());
        $this->service()->rememberPasswordHash((int) $user['id']);
        $this->container->auditService()->log('user.password', 'user', (int) $user['id']);
        $this->container->appSession()->setFlash('account_success', $this->t('auth.password_changed'));
        $this->container->appRedirect()->to(route('account.index'));
    }

    /** Загрузить аватар из профиля (POST, multipart). */
    public function avatarUpload(): void
    {
        $user = $this->requireUser();

        $file = $this->request()->getFiles('avatar');
        if (!is_array($file)) {
            $this->backWithError('account_error', $this->t('auth.avatar_missing'), route('account.index'));
        }

        try {
            $image = (new ImageProcessor($this->container->typedSettings()))->storeAvatar($file, (int) $user['id']);
        } catch (UploadException $e) {
            $this->backWithError('account_error', $e->getMessage(), route('account.index'));
        } catch (\Throwable $e) {
            Log::error('account.avatar: ' . $e->getMessage(), [
                'request_id' => $this->container->requestId()->get(),
                'place' => $e->getFile() . ':' . $e->getLine(),
            ]);

            $this->backWithError('account_error', $this->t('auth.avatar_failed'), route('account.index'));
        }

        $mediaId = $this->container->media()->create([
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
        $this->container->user()->setAvatar((int) $user['id'], $mediaId);

        if ($previousAvatar > 0 && $previousAvatar !== $mediaId) {
            $this->deleteAvatarMedia($previousAvatar);
        }
        $this->container->hooks()->doAction(Hooks::MEDIA_UPLOADED, $mediaId, $image);
        $this->container->auditService()->log('user.avatar', 'user', (int) $user['id'], ['media_id' => $mediaId]);
        $this->container->appSession()->setFlash('account_success', $this->t('auth.avatar_saved'));
        $this->container->appRedirect()->to(route('account.index'));
    }

    /** Снять аватар (POST). */
    public function avatarRemove(): void
    {
        $user = $this->requireUser();

        $previousAvatar = (int) ($user['avatar_id'] ?? 0);
        $this->container->user()->setAvatar((int) $user['id'], null);

        if ($previousAvatar > 0) {
            $this->deleteAvatarMedia($previousAvatar);
        }

        $this->container->auditService()->log('user.avatar_removed', 'user', (int) $user['id']);
        $this->container->appSession()->setFlash('account_success', $this->t('auth.avatar_removed'));
        $this->container->appRedirect()->to(route('account.index'));
    }

    /** Удалить медиафайл аватара, если он больше нигде не используется. */
    private function deleteAvatarMedia(int $mediaId): void
    {
        $item = $this->container->media()->find($mediaId);
        if ($item === null) {
            return;
        }

        $path = (string) ($item['path'] ?? '');
        if ($this->container->media()->usedInEntries($mediaId, $path) > 0) {
            return;
        }

        ImageProcessor::deleteFiles($path);
        $this->container->media()->delete($mediaId);
    }
}
