<?php

declare(strict_types=1);

namespace App\Bootstrap\Events;

use App\Services\Analytics\Analytics;
use App\Services\Auth\AuthService;
use App\Services\Cache\PageCache;
use App\Services\Maintenance\Maintenance;
use App\Services\Security\Csrf;
use Hleb\Base\Event;
use Hleb\Constructor\Attributes\Dependency;
use Hleb\Static\Response;

#[Dependency]
final class ControllerEvent extends Event
{
    /**
     * Перед вызовом метода контроллера.
     *
     * 1. Любое изменение данных (не GET) сбрасывает страничный кэш.
     * 2. Загружаются активные плагины (однократно) — их хуки доступны в запросе.
     * 3. В режиме обслуживания публичная часть закрывается заглушкой.
     * 4. Для анонимного GET отдаётся готовая страница из кэша (или 304).
     *
     * @param array<int, mixed> $arguments
     * @return array<int, mixed>|false
     */
    public function before(string $class, string $method, array $arguments): array|false
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && !$this->invalidatesPrecisely()) {
            PageCache::flush();
        }

        $this->container->plugins()->boot();

        // Аналитика выводится в стандартную точку head.end, которую вызывают темы.
        $this->container->hooks()->addAction('head.end', static function (): void {
            echo Analytics::head();
        });

        if ($this->maintenanceBlocked()) {
            \Hleb\Static\Redirect::to('/maintenance');
        }

        if (PageCache::allowed()) {
            $cached = PageCache::read(PageCache::key());
            if ($cached !== null) {
                $this->serveCached($cached);
            }
        }

        return $arguments;
    }

    /**
     * После вызова контроллера: заголовки безопасности и сохранение
     * анонимной HTML-страницы в кэш.
     */
    public function after(string $class, string $method, mixed &$result): void
    {
        $this->securityHeaders();

        if (PageCache::allowed()
            && session_status() !== PHP_SESSION_ACTIVE
            && is_string($result)
            && $result !== ''
            && Response::getStatus() === 200
            && $this->isHtmlResponse()
        ) {
            PageCache::write(PageCache::key(), $result);

            // Токен формы живёт в cookie посетителя, а не в HTML: страницу
            // можно отдавать из общего кэша.
            Csrf::ensureCookie();

            // Заголовки кэширования ставим уже на первом ответе, чтобы браузер
            // мог перепроверять страницу по ETag там, где сервер его пропускает.
            if ($this->isDebug()) {
                Response::setHeader('X-Cache', 'miss');
            }
            Response::setHeader('ETag', PageCache::etag($result));
            Response::setHeader('Cache-Control', 'private, max-age=' . PageCache::maxAge());
        }

        // Обслуживание без cron: выполняется уже после отправки ответа.
        // Служебные адреса не трогаем: /cron запускает обслуживание сам,
        // а /healthz должен отвечать быстро.
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        if (!str_starts_with($path, '/cron/') && $path !== '/healthz') {
            (new Maintenance())->scheduleAfterResponse();
        }
    }

    /**
     * Отдача страницы из кэша.
     *
     * @param array{html:string,mtime:int} $cached
     */
    private function serveCached(array $cached): never
    {
        $etag = PageCache::etag($cached['html']);

        $this->securityHeaders();

        // У посетителя может не быть CSRF-cookie: страница из кэша общая,
        // а токен формы привязан к конкретному браузеру.
        Csrf::ensureCookie();

        if ($this->isDebug()) {
            header('X-Cache: hit');
        }
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: private, max-age=' . PageCache::maxAge());
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $cached['mtime']) . ' GMT');

        $noneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        if ($noneMatch !== '' && $noneMatch === $etag) {
            http_response_code(304);
            exit;
        }

        echo $cached['html'];
        exit;
    }

    private function isDebug(): bool
    {
        return filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOL);
    }

    /**
     * Эти POST-запросы сами точечно инвалидируют кэш: комментарии и реакции
     * приходят часто, и стирать из-за них все 300 страниц незачем.
     */
    private function invalidatesPrecisely(): bool
    {
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        return $path === '/reactions/toggle' || str_starts_with($path, '/comment');
    }

    /**
     * Ответ контроллера — HTML? Явно заданный Content-Type имеет приоритет,
     * иначе считаем ответ страницей (обычные контроллеры возвращают строку).
     */
    private function isHtmlResponse(): bool
    {
        foreach (Response::getHeaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Content-Type') !== 0) {
                continue;
            }

            $contentType = is_array($value) ? implode(';', $value) : (string) $value;

            return str_contains(strtolower($contentType), 'text/html');
        }

        return true;
    }

    /**
     * Режим обслуживания: закрываем публичную часть, кроме заглушки, статики и админки.
     * Администратор видит сайт как обычно.
     */
    private function maintenanceBlocked(): bool
    {
        try {
            if (!\App\Models\Settings::flag('service.maintenance')) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        foreach (['/maintenance', '/admin', '/login', '/register', '/logout', '/assets', '/uploads', '/install.php'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return false;
            }
        }

        try {
            $auth = new AuthService();
            $user = $auth->user();

            return $user === null || !\App\Models\User::isAdmin($user);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Глобальная политика безопасности HTTP-заголовков.
     *
     * Применяется к ответу каждого HTML-контроллера и к страницам из кэша:
     *   - X-Frame-Options: DENY            — запрет встраивания во фреймы (clickjacking)
     *   - X-Content-Type-Options: nosniff   — запрет переопределения MIME-типа
     *   - Referrer-Policy: strict-origin-when-cross-origin
     *   - Permissions-Policy: ограничение чувствительных возможностей браузера
     *   - Content-Security-Policy: CSP
     *   - HSTS (только по HTTPS)
     */
    private function securityHeaders(): void
    {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        $debugOn = filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOL);
        $cspScriptSrc = $debugOn ? "'self' 'unsafe-inline'" : "'self'";

        // Домены капчи разрешаем, только если она настроена и включена.
        $frameSrc = "'self'";
        $connectSrc = "'self'";
        try {
            $captchaSources = \App\Services\Security\Captcha::cspSources();
            if ($captchaSources !== []) {
                $cspScriptSrc .= ' ' . implode(' ', $captchaSources['script']);
                $frameSrc .= ' ' . implode(' ', $captchaSources['frame']);
                $connectSrc .= ' ' . implode(' ', $captchaSources['connect']);
            }
        } catch (\Throwable) {
            // Настройки недоступны — оставляем строгий CSP.
        }

        // Счётчики аналитики добавляют свои домены только когда включены.
        try {
            $analyticsSources = Analytics::cspSources();
            if ($analyticsSources['script'] !== []) {
                $cspScriptSrc .= ' ' . implode(' ', $analyticsSources['script']);
            }
            if ($analyticsSources['connect'] !== []) {
                $connectSrc .= ' ' . implode(' ', $analyticsSources['connect']);
            }
        } catch (\Throwable) {
            // Без аналитики CSP остаётся строгим.
        }

        // Заголовки ставим напрямую через header(): для страниц из кэша serveCached()
        // завершает запрос через exit, и отложенные заголовки Response до клиента
        // не доходят — CSP оставался бы статическим из public/index.php, без доменов капчи.
        header(
            'Content-Security-Policy: '
            . "default-src 'self'; "
            . "img-src 'self' data: https:; "
            . "style-src 'self' 'unsafe-inline'; "
            . "script-src $cspScriptSrc; "
            . "frame-src $frameSrc; "
            . "connect-src $connectSrc; "
            . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'"
        );

        if ($secure) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }

        // Демо-стенд не должен попадать в поиск.
        try {
            if (\App\Models\Settings::flag('service.demo')) {
                header('X-Robots-Tag: noindex, nofollow');
            }
        } catch (\Throwable) {
            // Настройки недоступны — заголовок просто не ставим.
        }
    }
}
