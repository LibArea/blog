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
     * Одноразовый nonce на запрос. Политика строится дважды (в index.php и в
     * ControllerEvent::after), значение должно совпадать внутри запроса.
     */
    private static ?string $nonce = null;

    public static function nonce(): string
    {
        return self::$nonce ??= base64_encode(random_bytes(16));
    }

    /**
     * @param list<string> $script  дополнительные источники script-src (капча, аналитика)
     * @param list<string> $frame   дополнительные источники frame-src (капча)
     * @param list<string> $connect дополнительные источники connect-src
     * @param list<string> $form    дополнительные источники form-action (платёжные шлюзы)
     */
    public static function policy(
        bool $debug = false,
        array $script = [],
        array $frame = [],
        array $connect = [],
        array $form = []
    ): string {
        // style-src и script-src по nonce: инлайн-стили и скрипты шаблонов
        // (JSON-LD, инициализация редактора и т.п.) подписаны nonce.
        $nonce = "'nonce-" . self::nonce() . "'";
        $styleSrc = "'self' " . $nonce . ($debug ? " 'unsafe-inline'" : '');
        $scriptSrc = "'self' " . $nonce . ($debug ? " 'unsafe-inline'" : '') . self::suffix($script);
        $frameSrc = "'self'" . self::suffix($frame);
        $connectSrc = "'self'" . self::suffix($connect);
        $formSrc = "'self'" . self::suffix($form);

        return "default-src 'self'; "
            . "img-src 'self' data: https:; "
            . "style-src $styleSrc; "
            . "script-src $scriptSrc; "
            . "frame-src $frameSrc; "
            . "connect-src $connectSrc; "
            . "worker-src 'self'; "
            . "object-src 'none'; "
            . "base-uri 'self'; form-action $formSrc; frame-ancestors 'none'";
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
