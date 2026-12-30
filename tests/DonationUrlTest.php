<?php

declare(strict_types=1);

use App\Services\Profile\DonationUrl;
use PHPUnit\Framework\TestCase;

/**
 * Внешняя ссылка на донат из профиля автора.
 */
final class DonationUrlTest extends TestCase
{
    public function testEmptyAndValidHttpsUrls(): void
    {
        $this->assertSame(
            ['valid' => true, 'value' => null, 'error' => null],
            DonationUrl::validate('')
        );
        $this->assertTrue(DonationUrl::validate('https://boosty.to/evg')['valid']);
        $this->assertTrue(DonationUrl::validate('https://example.com/pay?id=1')['valid']);
    }

    public function testRejectsUnsafeOrIncompleteUrls(): void
    {
        $urls = [
            'http://boosty.to/evg',
            'javascript:alert(1)',
            'https://',
            'https://user:pass@boosty.to/evg',
            'https://boosty.to/with space',
            'https://boosty.to/' . str_repeat('a', 500),
        ];

        foreach ($urls as $url) {
            $result = DonationUrl::validate($url);
            $this->assertFalse($result['valid'], $url);
        }
    }

    public function testAllowlistChecksExactDomainAndSubdomains(): void
    {
        $allowed = ['boosty.to'];

        $this->assertTrue(DonationUrl::validate('https://boosty.to/evg', true, $allowed)['valid']);
        $this->assertTrue(DonationUrl::validate('https://www.boosty.to/evg', true, $allowed)['valid']);

        $blocked = DonationUrl::validate('https://boosty.to.evil.com/pay', true, $allowed);
        $this->assertFalse($blocked['valid']);
        $this->assertSame(DonationUrl::ERROR_DOMAIN, $blocked['error']);

        $this->assertFalse(DonationUrl::validate('https://evil-boosty.to/pay', true, $allowed)['valid']);
        $this->assertTrue(DonationUrl::validate('https://example.com/pay', false, $allowed)['valid']);
    }

    public function testParseAndNormalizeDomainList(): void
    {
        $domains = DonationUrl::parseDomains(
            "Boosty.to\nhttps://donationalerts.com/user, *.yoomoney.ru; не-домен"
        );

        $this->assertSame(['boosty.to', 'donationalerts.com', 'yoomoney.ru'], $domains);
        $this->assertSame(
            'boosty.to, donationalerts.com',
            DonationUrl::normalizeDomainListInput("boosty.to\nDonationAlerts.com")
        );
        $this->assertTrue(DonationUrl::hostAllowed('www.boosty.to', ['boosty.to']));
        $this->assertFalse(DonationUrl::hostAllowed('evil-boosty.to', ['boosty.to']));
    }
}
