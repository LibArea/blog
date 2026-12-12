<?php

declare(strict_types=1);

use App\Services\Auth\Requests\RegisterRequest;
use PHPUnit\Framework\TestCase;

/**
 * Разбор формы регистрации: ник, адрес, пароль и подтверждение в прежнем
 * порядке проверок, с готовыми текстами ошибок.
 */
final class RegisterRequestTest extends TestCase
{
    /** @param array<string, mixed> $input */
    private function form(array $input): RegisterRequest
    {
        return RegisterRequest::fromArray($input + [
            'username' => 'author',
            'email' => 'author@example.com',
            'password' => 'StrongPass123',
            'password_confirmation' => 'StrongPass123',
        ], 'captcha');
    }

    public function testValidFormHasNoErrors(): void
    {
        $this->assertNull($this->form([])->firstError());
    }

    public function testUsernameIsTrimmedAndPasswordIsNot(): void
    {
        $form = RegisterRequest::fromArray([
            'username' => '  author  ',
            'email' => ' author@example.com ',
            'password' => ' pass with spaces ',
        ], 'captcha');

        $this->assertSame('author', $form->username());
        $this->assertSame('author@example.com', $form->email());
        $this->assertSame(' pass with spaces ', $form->password());
    }

    public function testShortUsernameCameFirst(): void
    {
        $error = $this->form(['username' => 'ab', 'email' => 'не-адрес'])->firstError();

        $this->assertSame('username', $error['field'] ?? null);
        $this->assertNotSame('', $error['message'] ?? '');
    }

    public function testLongUsernameIsRejected(): void
    {
        $error = $this->form(['username' => str_repeat('a', 51)])->firstError();

        $this->assertSame('username', $error['field'] ?? null);
    }

    public function testInvalidEmailComesAfterUsername(): void
    {
        $error = $this->form(['email' => 'не-адрес'])->firstError();

        $this->assertSame('email', $error['field'] ?? null);
        $this->assertSame('Некорректный email.', $error['message'] ?? null);
    }

    public function testWeakPasswordIsReportedBeforeConfirmMismatch(): void
    {
        $error = $this->form(['password' => 'short', 'password_confirmation' => 'other'])->firstError();

        $this->assertSame('password', $error['field'] ?? null);
        $this->assertNotSame(
            'auth.password_mismatch',
            $error['message'] ?? '',
            'сначала политика пароля, потом подтверждение'
        );
    }

    public function testPasswordMustMatchConfirmation(): void
    {
        $error = $this->form([
            'password' => 'StrongPass123',
            'password_confirmation' => 'StrongPass124',
        ])->firstError();

        $this->assertSame('password', $error['field'] ?? null);
        $this->assertNotSame('', $error['message'] ?? '');
    }

    public function testCaptchaTokenUsesConfiguredFieldName(): void
    {
        $form = RegisterRequest::fromArray(['g-recaptcha-response' => 'token-9'], 'g-recaptcha-response');

        $this->assertSame('token-9', $form->captchaToken());
    }
}
