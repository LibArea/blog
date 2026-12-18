<?php

declare(strict_types=1);

use App\Http\Request;
use App\Services\Auth\Requests\LoginRequest;
use PHPUnit\Framework\TestCase;

final class FormRegressionTest extends TestCase
{
    /** Проверяем только преобразование поля в DTO на синтетической строке. */
    public function testFormAndArrayPreserveTheSameInput(): void
    {
        $fields = ['password' => 'A & B'];
        $request = new Request($fields);
        self::assertSame(
            LoginRequest::fromArray($fields, 'captcha')->password(),
            LoginRequest::fromRequest($request, 'captcha')->password()
        );
    }
}
