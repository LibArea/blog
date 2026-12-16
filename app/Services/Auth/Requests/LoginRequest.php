<?php

declare(strict_types=1);

namespace App\Services\Auth\Requests;

use App\Services\I18n\TranslatorService;
use Hleb\Reference\RequestInterface;

/**
 * Поля формы входа: разбор и проверка формата адреса.
 *
 * Ничего не редиректит, не пишет флеши и не ходит в сеть — контроллер
 * получает готовые значения и сам решает, куда отправить посетителя.
 */
final class LoginRequest
{
    use RawValue;

    private function __construct(
        private readonly string $email,
        private readonly string $password,
        private readonly bool $remember,
        private readonly string $captcha,
    ) {
    }

    public static function fromRequest(RequestInterface $request, string $captchaField): self
    {
        return new self(
            trim(self::rawString($request->post('email')->value())),
            self::rawString($request->post('password')->value()),
            self::rawString($request->post('remember')->value()) === '1',
            (string) $request->post($captchaField)->asString(),
        );
    }

    /**
     * @param array<string, mixed> $input поля формы как есть (до trim)
     */
    public static function fromArray(array $input, string $captchaField): self
    {
        return new self(
            trim((string) ($input['email'] ?? '')),
            (string) ($input['password'] ?? ''),
            (string) ($input['remember'] ?? '') === '1',
            (string) ($input[$captchaField] ?? ''),
        );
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

    public function remember(): bool
    {
        return $this->remember;
    }

    public function captchaToken(): string
    {
        return $this->captcha;
    }

    /**
     * Первая ошибка формата: null — данные годятся для проверки пароля.
     *
     * @return array{field: string, message: string}|null
     */
    public function firstError(): ?array
    {
        if (!filter_var($this->email, FILTER_VALIDATE_EMAIL)) {
            return [
                'field' => 'email',
                'message' => TranslatorService::instance()->t('error.invalid_email'),
            ];
        }

        return null;
    }
}
