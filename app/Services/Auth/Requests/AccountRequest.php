<?php

declare(strict_types=1);

namespace App\Services\Auth\Requests;

use App\Services\I18n\TranslatorService;
use Hleb\Reference\RequestInterface;

/**
 * Поля формы профиля в личном кабинете.
 *
 * Проверяет только формат: длину имени и вид адреса. Смена адреса требует
 * текущего пароля и проверки на занятость — это уже забота контроллера,
 * потому что там база и троттлинг.
 */
final class AccountRequest
{
    use RawValue;

    private const USERNAME_MIN = 3;
    private const USERNAME_MAX = 50;

    private function __construct(
        private readonly string $username,
        private readonly string $email,
        private readonly string $currentPassword,
        private readonly bool $notifyReplies,
        private readonly bool $notifyActivity,
    ) {
    }

    public static function fromRequest(RequestInterface $request): self
    {
        return new self(
            trim(self::rawString($request->post('username')->value())),
            trim(self::rawString($request->post('email')->value())),
            self::rawString($request->post('current_password')->value()),
            self::rawString($request->post('notify_replies')->value()) === '1',
            self::rawString($request->post('notify_activity')->value()) === '1',
        );
    }

    /**
     * @param array<string, mixed> $input поля формы как есть (до trim)
     */
    public static function fromArray(array $input): self
    {
        return new self(
            trim((string) ($input['username'] ?? '')),
            trim((string) ($input['email'] ?? '')),
            (string) ($input['current_password'] ?? ''),
            (string) ($input['notify_replies'] ?? '') === '1',
            (string) ($input['notify_activity'] ?? '') === '1',
        );
    }

    public function username(): string
    {
        return $this->username;
    }

    public function email(): string
    {
        return $this->email;
    }

    /** Текущий пароль нужен только при смене адреса. */
    public function currentPassword(): string
    {
        return $this->currentPassword;
    }

    public function notifyReplies(): bool
    {
        return $this->notifyReplies;
    }

    public function notifyActivity(): bool
    {
        return $this->notifyActivity;
    }

    /**
     * Первая ошибка формата: null — данные можно сохранять.
     *
     * @return array{field: string, message: string}|null
     */
    public function firstError(): ?array
    {
        $t = static fn (string $key, array $params = []): string => TranslatorService::instance()->t($key, $params);

        $length = mb_strlen($this->username);
        if ($length < self::USERNAME_MIN || $length > self::USERNAME_MAX) {
            return ['field' => 'username', 'message' => $t('auth.username_len')];
        }

        if (!filter_var($this->email, FILTER_VALIDATE_EMAIL)) {
            return ['field' => 'email', 'message' => $t('error.invalid_email')];
        }

        return null;
    }
}
