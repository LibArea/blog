<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * HTTP-редирект без привязки к фреймворку.
 *
 * Сервис, которому нужно перенаправить клиента, зависит от этого интерфейса,
 * а не от Hleb\Static\Redirect. Hleb-адаптер (App\Models\HlebRedirectAdapter)
 * реализует интерфейс.
 */
interface Redirect
{
    /**
     * Перенаправить клиента на $url.
     */
    public function to(string $url, int $code = 302): void;
}
