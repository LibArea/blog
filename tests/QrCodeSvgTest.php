<?php

declare(strict_types=1);

use App\Services\Security\QrCodeSvg;
use PHPUnit\Framework\TestCase;

final class QrCodeSvgTest extends TestCase
{
    public function testGeneratesInlineSvgDataUri(): void
    {
        $uri = QrCodeSvg::dataUri('otpauth://totp/demo?secret=ABCDEF');

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri);

        $svg = (string) base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);

        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringNotContainsString('<?xml', $svg);
    }

    public function testEmptyDataGivesEmptyString(): void
    {
        $this->assertSame('', QrCodeSvg::dataUri(''));
    }
}
