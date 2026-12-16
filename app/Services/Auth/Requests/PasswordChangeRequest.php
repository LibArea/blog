<?php

declare(strict_types=1);

namespace App\Services\Auth\Requests;

use App\Services\I18n\TranslatorService;
use App\Services\Security\PasswordPolicy;
use Hleb\Reference\RequestInterface;

/**
 * Форма смены пароля в кабинете.
 *
 * Текущий пароль проверяет контроллер (это обращение к базе), здесь —
 * политика для нового пароля и совпадение с подтверждением.
 */
final class PasswordChangeRequest
{
    use RawValue;

    private function __construct(
        private readonly string $current,
        private readonly string $password,
        private readonly string $confirmation,
    ) {
    }

    public static function fromRequest(RequestInterface $request): self
    {
        return new self(
            self::rawString($request->post('current_password')->value()),
            self::rawString($request->post('password')->value()),
            self::rawString($request->post('password_confirmation')->value()),
        );
    }

    /**
     * @param array<string, mixed> $input поля формы как есть
     */
    public static function fromArray(array $input): self
    {
        return new self(
            (string) ($input['current_password'] ?? ''),
            (string) ($input['password'] ?? ''),
            (string) ($input['password_confirmation'] ?? ''),
        );
    }

    public function current(): string
    {
        return $this->current;
    }

    /** Пароль не обрезаем: пробелы в нём значимые. */
    public function password(): string
    {
        return $this->password;
    }

    /**
     * Политика пароля строится по адресу и имени владельца: одинаковые
     * с ними пароли отклоняются.
     *
     * @return array{field: string, message: string}|null
     */
    public function firstError(string $email, string $username): ?array
    {
        $problem = PasswordPolicy::check($this->password, $email, $username);
        if ($problem !== null) {
            return ['field' => 'password', 'message' => $problem];
        }

        if ($this->password !== $this->confirmation) {
            return [
                'field' => 'password_confirmation',
                'message' => TranslatorService::instance()->t('auth.password_mismatch'),
            ];
        }

        return null;
    }
}
