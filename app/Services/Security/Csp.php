<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Единая политика Content-Security-Policy.
 *
 * Заголовок ставится в двух местах: в public/index.php (ранние ответы, до
 * фреймворка) и в ControllerEvent::securityHeaders() (обычные ответы и страницы
 * из кэша). Чтобы политики не расходились, обе точки строят её здесь.
 */
final class Csp
{
    /**
     * @param list<string> $script  дополнительные источники script-src (капча, аналитика)
     * @param list<string> $frame   дополнительные источники frame-src (капча)
     * @param list<string> $connect дополнительные источники connect-src
     */
    public static function policy(
        bool $debug = false,
        array $script = [],
        array $frame = [],
        array $connect = []
    ): string {
        $scriptSrc = "'self'" . ($debug ? " 'unsafe-inline'" : '') . self::suffix($script);
        $frameSrc = "'self'" . self::suffix($frame);
        $connectSrc = "'self'" . self::suffix($connect);

        return "default-src 'self'; "
            . "img-src 'self' data: https:; "
            . "style-src 'self' 'unsafe-inline'; "
            . "script-src $scriptSrc; "
            . "frame-src $frameSrc; "
            . "connect-src $connectSrc; "
            . "worker-src 'self'; "
            . "object-src 'none'; "
            . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
    }

    /** @param list<string> $sources */
    private static function suffix(array $sources): string
    {
        $out = '';
        foreach ($sources as $source) {
            if (is_string($source) && $source !== '') {
                $out .= ' ' . $source;
            }
        }

        return $out;
    }
}