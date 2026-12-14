<?php

declare(strict_types=1);

use App\Services\Webmention\WebmentionService;
use PHPUnit\Framework\TestCase;

/**
 * SSRF-фильтр webmention: только http/https, порт 80/443, публичный IP
 * (IPv4 и IPv6), без локальных имён.
 */
final class WebmentionSsrfTest extends TestCase
{
    /**
     * @dataProvider blockedUrls
     */
    public function testBlockedUrls(string $url): void
    {
        $this->assertFalse(WebmentionService::isFetchableUrl($url));
    }

    /** @return array<string, array{0:string}> */
    public static function blockedUrls(): array
    {
        return [
            'loopback v4' => ['http://127.0.0.1/'],
            'private 10/8' => ['http://10.0.0.1/'],
            'private 192.168/16' => ['https://192.168.1.10/page'],
            'link-local' => ['http://169.254.169.254/latest/meta-data'],
            'cgnat' => ['http://100.64.0.1/'],
            'localhost' => ['http://localhost/'],
            'dot-local' => ['http://printer.local/'],
            'dot-internal' => ['http://db.internal/'],
            'loopback v6' => ['http://[::1]/'],
            'private v6' => ['http://[fd00::1]/'],
            'link-local v6' => ['http://[fe80::1]/'],
            'ftp scheme' => ['ftp://8.8.8.8/'],
            'file scheme' => ['file:///etc/passwd'],
            'bad port' => ['http://8.8.8.8:8080/'],
            'no host' => ['http:///path'],
        ];
    }

    public function testPublicIpLiteralsAreAllowed(): void
    {
        $this->assertTrue(WebmentionService::isFetchableUrl('http://8.8.8.8/'));
        $this->assertTrue(WebmentionService::isFetchableUrl('https://1.1.1.1/page'));
        $this->assertTrue(WebmentionService::isFetchableUrl('http://[2606:4700:4700::1111]/'));
    }
}
