<?php

declare(strict_types=1);

use App\Models\Notification;
use PHPUnit\Framework\TestCase;

/**
 * Адрес перехода из уведомления: только локальный путь, без открытого редиректа.
 */
final class NotificationUrlTest extends TestCase
{
    public function testLocalPathsAreKept(): void
    {
        $this->assertSame('/', Notification::safeUrl('/'));
        $this->assertSame('/vtoraya-zapis', Notification::safeUrl('/vtoraya-zapis'));
        $this->assertSame('/vtoraya-zapis#comment-12', Notification::safeUrl('/vtoraya-zapis#comment-12'));
        $this->assertSame('/admin/comments?status=pending', Notification::safeUrl(' /admin/comments?status=pending '));
    }

    public function testExternalUrlsAreRejected(): void
    {
        $this->assertSame('/notifications', Notification::safeUrl('https://evil.example/x'));
        $this->assertSame('/notifications', Notification::safeUrl('http://evil.example'));
        $this->assertSame('/notifications', Notification::safeUrl('//evil.example/x'));
        $this->assertSame('/notifications', Notification::safeUrl('javascript:alert(1)'));
        $this->assertSame('/notifications', Notification::safeUrl(''));
        $this->assertSame('/notifications', Notification::safeUrl('   '));
    }

    public function testControlCharactersAndBackslashesAreRejected(): void
    {
        $this->assertSame('/notifications', Notification::safeUrl("/a\\b"));
        $this->assertSame('/notifications', Notification::safeUrl("/a\nb"));
        $this->assertSame('/notifications', Notification::safeUrl("/a\rb"));
        $this->assertSame('/notifications', Notification::safeUrl("/a\0b"));
    }
}
