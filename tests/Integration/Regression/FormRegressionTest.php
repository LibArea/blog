<?php

declare(strict_types=1);

use App\Services\Auth\Requests\LoginRequest;
use Hleb\HttpMethods\Specifier\DataType;
use Hleb\Reference\RequestInterface;
use PHPUnit\Framework\TestCase;

final class FormRegressionTest extends TestCase
{
    /** Проверяем только преобразование поля в DTO на синтетической строке. */
    public function testFormAndArrayPreserveTheSameInput(): void
    {
        $fields = ['password' => 'A & B'];
        $request = $this->createStub(RequestInterface::class);
        $request->method('post')->willReturnCallback(
            static fn ($field) => new DataType($fields[$field] ?? null)
        );
        self::assertSame(
            LoginRequest::fromArray($fields, 'captcha')->password(),
            LoginRequest::fromRequest($request, 'captcha')->password()
        );
    }
}
