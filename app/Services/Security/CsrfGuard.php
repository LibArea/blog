<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Правила CSRF для HTTP-события: какие запросы требуют токен, прошёл ли он,
 * куда вернуть при отказе и был ли запрос AJAX.
 *
 * Логика вынесена из ControllerEvent; Hleb здесь не упоминается.
 */
final class CsrfGuard
{
    /**
     * Пути, где CSRF не применяется: у них своя проверка источника.
     *
     * Вебхуки платёжных плагинов проверяют подпись/платёж по протоколу
     * провайдера, а /pay/return только перенаправляет на страницу заказа.
     */
    private const EXEMPT = [
        '/webmention',
        '/pay/return',
        '/plugin/yookassa/webhook',
        '/plugin/robokassa/result',
        // One-click отписка из почтовых клиентов (RFC 8058): без CSRF-поля,
        // запрос защищён секретным токеном подписчика в адресе.
        '/newsletter/unsubscribe',
    ];

    /** Изменяющий запрос требует CSRF-токен, кроме явных исключений. */
    public function required(): bool
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }

        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        return !in_array($path, self::EXEMPT, true);
    }

    /** Токен из заголовка загрузчика или из поля формы. */
    public function passed(): bool
    {
        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

        if ($token === '') {
            $token = (string) ($_POST['csrf'] ?? '');
        }

        return Csrf::validate($token);
    }

    /** Адрес возврата: свой Referer, иначе корень админки или сайта. */
    public function returnPath(): string
    {
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $host = parse_url($referer, PHP_URL_HOST);
        $current = (string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));

        if (is_string($host) && $host !== '' && strcasecmp($host, $current) === 0) {
            return (string) (parse_url($referer, PHP_URL_PATH) ?: '/');
        }

        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        return str_starts_with($path, '/admin') ? '/admin' : '/';
    }

    /** Запрос пришёл из AJAX/fetch (или клиент не ждёт HTML). */
    public function isAjaxRequest(): bool
    {
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));

        return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            || ($accept !== '' && !str_contains($accept, 'text/html'));
    }
}
