<?php

declare(strict_types=1);

use App\Services\Auth\Requests\LoginRequest;
use PHPUnit\Framework\TestCase;

/**
 * Разбор формы входа: обрезка адреса, пароль без изменений, флаг «запомнить»,
 * токен капчи и первая ошибка формата.
 */
final class LoginRequestTest extends TestCase
{
    public function testEmailIsTrimmedAndPasswordKeptAsIs(): void
    {
        $form = LoginRequest::fromArray([
            'email' => '  user@example.com ',
            'password' => ' secret ',
        ], 'captcha');

        $this->assertSame('user@example.com', $form->email());
        $this->assertSame(' secret ', $form->password(), 'пробелы в пароле значимые');
    }

    public function testRememberFlagAcceptsOnlyOne(): void
    {
        $this->assertTrue(LoginRequest::fromArray(['remember' => '1'], 'captcha')->remember());
        $this->assertFalse(LoginRequest::fromArray(['remember' => 'on'], 'captcha')->remember());
        $this->assertFalse(LoginRequest::fromArray(['remember' => 'true'], 'captcha')->remember());
        $this->assertFalse(LoginRequest::fromArray([], 'captcha')->remember());
    }

    public function testCaptchaTokenUsesConfiguredFieldName(): void
    {
        $form = LoginRequest::fromArray([
            'g-recaptcha-response' => 'token-123',
            'captcha' => 'другой',
        ], 'g-recaptcha-response');

        $this->assertSame('token-123', $form->captchaToken());
    }

    public function testValidEmailHasNoErrors(): void
    {
        $form = LoginRequest::fromArray(['email' => 'user@example.com', 'password' => 'x'], 'captcha');

        $this->assertNull($form->firstError());
    }

    public function testInvalidEmailPointsToEmailField(): void
    {
        $form = LoginRequest::fromArray(['email' => 'не-адрес'], 'captcha');

        $error = $form->firstError();
        $this->assertSame('email', $error['field'] ?? null);
        $this->assertSame('Некорректный email.', $error['message'] ?? null);
    }

    public function testMissingEmailCountsAsInvalid(): void
    {
        $form = LoginRequest::fromArray([], 'captcha');

        $this->assertSame('email', $form->firstError()['field'] ?? null);
    }
}
