<?php

declare(strict_types=1);

use App\Services\Http\PayloadLimit;
use PHPUnit\Framework\TestCase;

/**
 * Ранняя проверка размера запроса: разбор post_max_size и CONTENT_LENGTH.
 */
final class PayloadLimitTest extends TestCase
{
    public function testIniBytesParsesShorthand(): void
    {
        $this->assertSame(0, PayloadLimit::iniBytes(''));
        $this->assertSame(0, PayloadLimit::iniBytes('0'));
        $this->assertSame(1024, PayloadLimit::iniBytes('1K'));
        $this->assertSame(8 * 1024 * 1024, PayloadLimit::iniBytes('8M'));
        $this->assertSame(1024 * 1024 * 1024, PayloadLimit::iniBytes('1G'));
        $this->assertSame(2048, PayloadLimit::iniBytes('2048'));
    }

    public function testContentLengthParsesOnlyDigits(): void
    {
        $this->assertSame(123, PayloadLimit::contentLength('123'));
        $this->assertSame(123, PayloadLimit::contentLength(' 123 '));
        $this->assertNull(PayloadLimit::contentLength(null));
        $this->assertNull(PayloadLimit::contentLength(''));
        $this->assertNull(PayloadLimit::contentLength('abc'));
        $this->assertNull(PayloadLimit::contentLength(['1']));
    }

    public function testExceedsPostMaxSize(): void
    {
        $limit = PayloadLimit::iniBytes((string) ini_get('post_max_size'));
        if ($limit <= 0) {
            $this->markTestSkipped('post_max_size не ограничен в этом окружении.');
        }

        $this->assertTrue(PayloadLimit::exceedsPostMaxSize($limit + 1));
        $this->assertFalse(PayloadLimit::exceedsPostMaxSize($limit));
    }
}
