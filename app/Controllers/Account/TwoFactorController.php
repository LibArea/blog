<?php

declare(strict_types=1);

namespace App\Controllers\Account;

use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Models\Settings;
use App\Models\User;
use App\Services\Auth\Requests\RawValue;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\QrCodeSvg;
use App\Services\Security\Totp;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Настройка второго фактора из кабинета: включение, подтверждение, отключение.
 */
final class TwoFactorController extends Controller
{
    use AccountHelpers;
    use Translates;
    use RawValue;

    /**
     * Подготовить включение 2FA: сгенерировать секрет и recovery-коды.
     * Секрет и коды держим в сессии до подтверждения.
     */
    public function twoFactorSetup(): string
    {
        $user = $this->requireUser();
        if (!$this->service()->totpAllowedFor($user)) {
            Redirect::to('/account');
        }

        $secret = Totp::generateSecret();
        $recovery = Totp::generateRecoveryCodes();

        Session::set('totp_setup_secret', $secret);
        Session::set('totp_setup_recovery', array_column($recovery, 'plain'));

        $siteName = (string) Settings::value('site.name');
        $label = (string) ($user['username'] ?? 'admin');
        $otpauth = Totp::otpauthUri($label, $siteName, $secret);

        return $this->container->viewFinder()->render('auth/totp-setup', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.title.two_factor'),
            'csrf' => Csrf::token(),
            'secret' => $secret,
            'otpauth' => $otpauth,
            'qr_data_uri' => QrCodeSvg::dataUri($otpauth),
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

        $user = $this->requireUser();
        $secret = (string) Session::get('totp_setup_secret');
        $recoveryPlain = Session::get('totp_setup_recovery');
        $code = trim((string) $this->request()->post('code')->asString());

        if ($secret === '' || !is_array($recoveryPlain) || $recoveryPlain === []) {
            Redirect::to('/account');
        }

        // Смена второго фактора из захваченной сессии невозможна без пароля.
        if (!User::verifyPassword($user, self::rawString($this->request()->post('password')->value()))) {
            $this->backWithError('form', $this->t('auth.current_password_wrong'), '/account/totp/setup');
        }

        if (!Totp::verify($secret, $code)) {
            $this->backWithError('form', $this->t('auth.totp_invalid'), '/account/totp/setup');
        }

        // Сохраняем только хеши recovery-кодов (password_hash с солью).
        $hashes = array_map(
            static fn (string $plain): string => Totp::hashRecovery($plain),
            $recoveryPlain
        );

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

        $user = $this->requireUser();
        if (!User::totpEnabled($user)) {
            Redirect::to('/account');
        }

        // Одного кода мало: отключение из чужой сессии требует и пароля.
        if (!User::verifyPassword($user, self::rawString($this->request()->post('password')->value()))) {
            $this->backWithError('account_error', $this->t('auth.current_password_wrong'), '/account');
        }

        $code = trim((string) $this->request()->post('code')->asString());
        $secret = User::totpSecret($user);
        $recovery = User::totpRecovery($user);

        $confirmed = false;

        if ($secret !== null && Totp::verify($secret, $code)) {
            $confirmed = true;
        } elseif ($recovery !== []) {
            [$left, $ok] = Totp::verifyAndConsumeRecovery($recovery, $code);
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
}
