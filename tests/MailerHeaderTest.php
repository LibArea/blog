<?php

declare(strict_types=1);

use App\Services\Mail\Mailer;
use PHPUnit\Framework\TestCase;

final class MailerHeaderTest extends TestCase
{
    /** Значение заголовка не может добавить чужую строку (Bcc, Content-Type). */
    public function testHeaderValueStripsLineBreaks(): void
    {
        $encode = $this->encoder();

        $ascii = $encode("Hello\r\nBcc: evil@example.com");
        $this->assertStringNotContainsString("\r", $ascii);
        $this->assertStringNotContainsString("\n", $ascii);

        $unicode = $encode("Тема\r\nBcc: evil@example.com");
        $this->assertStringNotContainsString("\r", $unicode);
        $this->assertStringNotContainsString("\n", $unicode);
        $this->assertStringStartsWith('=?UTF-8?B?', $unicode);

        $decoded = base64_decode(substr($unicode, 10, -2), true);
        $this->assertIsString($decoded);
        $this->assertStringNotContainsString("\n", $decoded);
    }

    public function testPlainValueIsKept(): void
    {
        $this->assertSame('My blog', ($this->encoder())('My blog'));
    }

    private function encoder(): callable
    {
        $method = new ReflectionMethod(Mailer::class, 'encodeHeader');
        $method->setAccessible(true);

        return static fn (string $value): string => (string) $method->invoke(null, $value);
    }
}
