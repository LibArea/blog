<?php

declare(strict_types=1);

namespace App\Services\Auth\Requests;

use App\Services\I18n\TranslatorService;
use App\Services\Security\PasswordPolicy;
use Hleb\Reference\RequestInterface;

/**
 * Поля формы регистрации: разбор и проверки формата.
 *
 * Ник, адрес и пароль проверяются здесь; занятость адреса — уже дело
 * контроллера, потому что это запрос к базе, а не формат.
 */
final class RegisterRequest
{
    use RawValue;

    private const USERNAME_MIN = 3;
    private const USERNAME_MAX = 50;

    private function __construct(
        private readonly string $username,
        private readonly string $email,
        private readonly string $password,
        private readonly string $confirmation,
        private readonly string $captcha,
    ) {
    }

    public static function fromRequest(RequestInterface $request, string $captchaField): self
    {
        return new self(
            trim(self::rawString($request->post('username')->value())),
            trim(self::rawString($request->post('email')->value())),
            self::rawString($request->post('password')->value()),
            self::rawString($request->post('password_confirmation')->value()),
            (string) $request->post($captchaField)->asString(),
        );
    }

    /**
     * @param array<string, mixed> $input поля формы как есть (до trim)
     */
    public static function fromArray(array $input, string $captchaField): self
    {
        return new self(
            trim((string) ($input['username'] ?? '')),
            trim((string) ($input['email'] ?? '')),
            (string) ($input['password'] ?? ''),
            (string) ($input['password_confirmation'] ?? ''),
            (string) ($input[$captchaField] ?? ''),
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

    /** Пароль не обрезаем: пробелы в нём значимые. */
    public function password(): string
    {
        return $this->password;
    }

    public function captchaToken(): string
    {
        return $this->captcha;
    }

    /**
     * Первая ошибка формата в том же порядке, что и раньше в контроллере.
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

        $problem = PasswordPolicy::check($this->password, $this->email, $this->username);
        if ($problem !== null) {
            return ['field' => 'password', 'message' => $problem];
        }

        if ($this->password !== $this->confirmation) {
            return ['field' => 'password', 'message' => $t('auth.password_mismatch')];
        }

        return null;
    }
}
