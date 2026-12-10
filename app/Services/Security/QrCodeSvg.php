<?php

declare(strict_types=1);

namespace App\Services\Security;

use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * QR-код в виде inline SVG data-URI.
 *
 * Генерируется локально (endroid/qr-code), без внешних сервисов:
 * секрет TOTP не должен уходить в сторонние API.
 */
final class QrCodeSvg
{
    /** @return string data-URI или пустая строка, если генерация не удалась */
    public static function dataUri(string $data, int $size = 260): string
    {
        if ($data === '') {
            return '';
        }

        try {
            $qrCode = new QrCode(
                data: $data,
                size: $size,
                margin: 8,
            );

            $result = (new SvgWriter())->write($qrCode, null, null, [
                SvgWriter::WRITER_OPTION_EXCLUDE_XML_DECLARATION => true,
            ]);

            return 'data:image/svg+xml;base64,' . base64_encode($result->getString());
        } catch (\Throwable) {
            return '';
        }
    }
}
