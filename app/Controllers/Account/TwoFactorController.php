<?php

declare(strict_types=1);

namespace App\Controllers\Account;

use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Services\Auth\Requests\RawValue;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\QrCodeSvg;
use App\Services\Security\Totp;
use Hleb\Base\Controller;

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
            $this->container->appRedirect()->to(route('account.index'));
        }

        $secret = Totp::generateSecret();
        $recovery = Totp::generateRecoveryCodes();

        $this->container->appSession()->set('totp_setup_secret', $secret);
        $this->container->appSession()->set('totp_setup_recovery', array_column($recovery, 'plain'));

        $siteName = (string) $this->container->typedSettings()->value('site.name');
        $label = (string) ($user['username'] ?? 'admin');
        $otpauth = Totp::otpauthUri($label, $siteName, $secret);

        return $this->container->viewFinder()->render('auth/totp-setup', [
            'hide_sidebar' => true,
            'wide_content' => true,
            'title' => $this->t('auth.title.two_factor'),
            'csrf' => Csrf::token(),
            'secret' => $secret,
            'otpauth' => $otpauth,
            'qr_data_uri' => QrCodeSvg::dataUri($otpauth),
            'recovery' => array_column($recovery, 'plain'),
            'error' => $this->container->appSession()->getFlash('form'),
        ]);
    }

    /**
     * Подтвердить включение 2FA: проверить код, сохранить секрет и recovery.
     */
    public function twoFactorConfirm(): void
    {

        $user = $this->requireUser();
        $secret = (string) $this->container->appSession()->get('totp_setup_secret');
        $recoveryPlain = $this->container->appSession()->get('totp_setup_recovery');
        $code = trim((string) $this->request()->post('code')->asString());

        if ($secret === '' || !is_array($recoveryPlain) || $recoveryPlain === []) {
            $this->container->appRedirect()->to(route('account.index'));
        }

        // Смена второго фактора из захваченной сессии невозможна без пароля.
        if (!$this->container->user()->verifyPassword($user, self::rawString($this->request()->post('password')->value()))) {
            $this->backWithError('form', $this->t('auth.current_password_wrong'), route('account.totp.setup'));
        }

        if (!Totp::verify($secret, $code)) {
            $this->backWithError('form', $this->t('auth.totp_invalid'), route('account.totp.setup'));
        }

        // Сохраняем только хеши recovery-кодов (password_hash с солью).
        $hashes = array_map(
            static fn (string $plain): string => Totp::hashRecovery($plain),
            $recoveryPlain
        );

        $this->container->user()->enableTotp((int) $user['id'], $secret, $hashes);

        $this->container->appSession()->set('totp_setup_secret', null);
        $this->container->appSession()->set('totp_setup_recovery', null);
        $this->container->auditService()->log('auth.totp_enabled', 'user', (int) $user['id']);
        $this->container->appSession()->setFlash('form_success', $this->t('auth.totp_enabled_ok'));

        $this->container->appRedirect()->to(route('account.index'));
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

        $user = $this->requireUser();
        if (!$this->container->user()->totpEnabled($user)) {
            $this->container->appRedirect()->to(route('account.index'));
        }

        // Одного кода мало: отключение из чужой сессии требует и пароля.
        if (!$this->container->user()->verifyPassword($user, self::rawString($this->request()->post('password')->value()))) {
            $this->backWithError('account_error', $this->t('auth.current_password_wrong'), route('account.index'));
        }

        $code = trim((string) $this->request()->post('code')->asString());
        $secret = $this->container->user()->totpSecret($user);
        $recovery = $this->container->user()->totpRecovery($user);

        $confirmed = false;

        if ($secret !== null && Totp::verify($secret, $code)) {
            $confirmed = true;
        } elseif ($recovery !== []) {
            [$left, $ok] = Totp::verifyAndConsumeRecovery($recovery, $code);
            if ($ok) {
                // Использованный recovery-код вычёркиваем даже при отключении.
                $this->container->user()->setTotpRecovery((int) $user['id'], $left);
                $confirmed = true;
            }
        }

        if (!$confirmed) {
            $this->backWithError('account_error', $this->t('auth.totp_invalid'), route('account.index'));
        }

        $this->container->user()->disableTotp((int) $user['id']);
        $this->container->auditService()->log('auth.totp_disabled', 'user', (int) $user['id']);
        $this->container->appSession()->setFlash('form_success', $this->t('auth.totp_disabled_ok'));

        $this->container->appRedirect()->to(route('account.index'));
    }
}
