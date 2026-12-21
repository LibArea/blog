<?php

declare(strict_types=1);

namespace App\Bootstrap\Events;

use App\Bootstrap\Env;
use App\Services\Hooks\Hooks;
use App\Services\Analytics\Analytics;
use App\Services\Analytics\PostViews;
use App\Services\Consent\Consent;
use App\Services\Seo\IndexNow;
use App\Services\Auth\AuthService;
use App\Services\Access\SiteAccess;
use App\Services\Cache\PageCache;
use App\Services\Maintenance\Maintenance;
use App\Services\Security\Csp;
use App\Services\Security\Csrf;
use App\Services\I18n\TranslatorService;
use Hleb\Base\Event;
use Hleb\Constructor\Attributes\Dependency;
use Hleb\Static\Redirect;
use Hleb\Static\Response;
use Hleb\Static\Session;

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
        if ($this->csrfRequired() && !$this->csrfPassed()) {
            $this->rejectCsrf();

            return false;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
            && !$this->invalidatesPrecisely()
            && !$this->leavesPageCacheIntact()
        ) {
            PageCache::flush();
        }

        $this->container->plugins()->boot();

        // IndexNow: уведомляем Яндекс и Bing при изменении опубликованных записей.
        $this->container->hooks()->addAction(Hooks::POST_SAVED, static function (int $id, array $data = [], bool $isNew = false): void {
            IndexNow::notifyPostSaved($id);
        });
        $this->container->hooks()->addAction(Hooks::POST_DELETED, static function (int $id): void {
            IndexNow::notifyPostDeleted($id);
        });

        // Баннер согласия идёт раньше аналитики: consent.js должен успеть
        // определить настройки до загрузки счётчиков.
        $this->container->hooks()->addAction(Hooks::HEAD_END, static function (): void {
            echo Consent::head();
        });
        // Аналитика выводится в стандартную точку head.end, которую вызывают темы.
        $this->container->hooks()->addAction(Hooks::HEAD_END, static function (): void {
            echo Analytics::head();
        });

        if ($this->maintenanceBlocked()) {
            \Hleb\Static\Redirect::to(route('maintenance'));
        }

        if ($this->enforceSiteAccess()) {
            return false;
        }

        if (PageCache::allowed()) {
            $key = PageCache::key();
            $cached = PageCache::read($key);
            if ($cached !== null) {
                $postId = PageCache::postIdFor($key);
                if ($postId !== null) {
                    PostViews::record($postId);
                }
                $this->serveCached($cached);
            }
        }

        return $arguments;
    }

    /**
     * Пути, где CSRF не применяется: у них своя проверка источника.
     *
     * Вебхуки платёжных плагинов проверяют подпись/платёж по протоколу
     * провайдера, а /pay/return только перенаправляет на страницу заказа.
     */
    private const CSRF_EXEMPT = [
        '/webmention',
        '/pay/return',
        '/plugin/yookassa/webhook',
        '/plugin/robokassa/result',
    ];

    /** Изменяющий запрос требует CSRF-токен, кроме явных исключений. */
    private function csrfRequired(): bool
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }

        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        return !in_array($path, self::CSRF_EXEMPT, true);
    }

    /** Токен из заголовка загрузчика или из поля формы. */
    private function csrfPassed(): bool
    {
        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

        if ($token === '') {
            $token = (string) ($_POST['csrf'] ?? '');
        }

        return Csrf::validate($token);
    }

    /** Отказ без CSRF: JSON для AJAX, возврат на исходную страницу для форм. */
    private function rejectCsrf(): void
    {
        $message = TranslatorService::instance()->t('error.session_short');

        Session::setFlash('admin_error', $message);

        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        $isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            || ($accept !== '' && !str_contains($accept, 'text/html'));

        if ($isAjax) {
            Response::setHeader('Content-Type', 'application/json; charset=utf-8');
            // Тело только через ответ HLEB: echo до отправки статуса сбрасывает
            // заголовки при output_buffering=0 и отказ превращается в 200.
            Response::set(
                (string) json_encode(['success' => 0, 'message' => $message], JSON_UNESCAPED_UNICODE),
                403
            );

            return;
        }

        Redirect::to($this->returnPath());
    }

    /** Адрес возврата: свой Referer, иначе корень админки или сайта. */
    private function returnPath(): string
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
    /**
     * После вызова контроллера: заголовки безопасности и сохранение
     * анонимной HTML-страницы в кэш.
     */
    public function after(string $class, string $method, mixed &$result): void
    {
        $this->securityHeaders();

        // CSRF-cookie нужна на любой странице с формой, даже если она не попадёт
        // в кэш (новый посетитель с utm-меткой): иначе токен формы пуст.
        if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            Csrf::ensureCookie();
        }

        if (PageCache::allowed()
            && session_status() !== PHP_SESSION_ACTIVE
            && is_string($result)
            && $result !== ''
            && Response::getStatus() === 200
            && $this->isHtmlResponse()
        ) {
            PageCache::write(PageCache::key(), $result);
            $etagSource = PageCache::normalize($result);

            // Токен формы живёт в cookie посетителя, а не в HTML: страницу
            // можно отдавать из общего кэша.
            Csrf::ensureCookie();

            // Заголовки кэширования ставим уже на первом ответе, чтобы браузер
            // мог перепроверять страницу по ETag там, где сервер его пропускает.
            if ($this->isDebug()) {
                Response::setHeader('X-Cache', 'miss');
            }
            Response::setHeader('ETag', PageCache::etag($etagSource));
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

        // Всегда отдаём 200 с телом и nonce текущего запроса: при 304 браузер
        // оставил бы старый HTML со старым nonce, а заголовок CSP пришёл бы
        // уже с новым — встроенные стили перестали бы применяться.
        echo PageCache::render($cached['html']);
        exit;
    }

    private function isDebug(): bool
    {
        return Env::debug();
    }

    /**
     * Эти POST-запросы сами точечно инвалидируют кэш: комментарии и реакции
     * приходят часто, и стирать из-за них все 300 страниц незачем.
     */
    private function invalidatesPrecisely(): bool
    {
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        if ($path === '/reactions/toggle' || str_starts_with($path, '/comment')) {
            return true;
        }

        // Личный черновик редактора не меняет публичные страницы: полный сброс
        // кэша нужен только при сохранении/публикации самой записи.
        return preg_match('~^/admin/(?:posts|type/[a-z0-9._-]+)/\d+/autosave$~i', $path) === 1;
    }

    /**
     * POST-запросы, которые не меняют публичный HTML: вход, регистрация,
     * восстановление пароля, обратная связь, разблокировка сайта и прочие
     * действия только с сессией пользователя. Сбрасывать из-за них весь
     * страничный кэш нельзя: CSRF-токен доступен любому гостю, и он мог бы
     * обнулять кэш частыми запросами к форме входа.
     */
    private function leavesPageCacheIntact(): bool
    {
        $path = rtrim((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'), '/');

        if (preg_match('#^(?:/[a-z]{2,3})?/(?:login|login/2fa|logout|register|forgot|contact|questions/ask|access)$#', $path) === 1) {
            return true;
        }

        if (preg_match('#^(?:/[a-z]{2,3})?/reset/[A-Za-z0-9_-]+$#', $path) === 1
            || preg_match('#^/verify-email/\d+/[A-Za-z0-9_-]+$#', $path) === 1
            || preg_match('#^/account/oauth/[a-z0-9_-]+/unlink$#', $path) === 1
        ) {
            return true;
        }

        return in_array($path, [
            '/account/verify/resend',
            '/account/password',
            '/account/totp/confirm',
            '/account/totp/disable',
        ], true);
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
     * Режим доступа к публичной части (open / members / password).
     *
     * Возвращает true, если запрос уже обработан: для лент/API/sitemap — 403,
     * иначе редирект на страницу входа (/access или /login).
     */
    private function enforceSiteAccess(): bool
    {
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        // Открытый режим, исключённые пути и уже разблокированный паролем
        // сайт не требуют проверки пользователя.
        if (!SiteAccess::blocks($path, false)) {
            return false;
        }

        $authenticated = false;

        try {
            $auth = new AuthService();
            $authenticated = $auth->check();
        } catch (\Throwable) {
            $authenticated = false;
        }

        if (!SiteAccess::blocks($path, $authenticated)) {
            return false;
        }

        if (SiteAccess::isMachinePath($path)) {
            Response::setHeader('Content-Type', 'application/json; charset=utf-8');
            Response::set(
                (string) json_encode(['error' => 'Forbidden'], JSON_UNESCAPED_UNICODE),
                403
            );

            return true;
        }

        Redirect::to(SiteAccess::mode() === SiteAccess::MODE_PASSWORD ? route('site.access') : route('login'));

        return true;
    }

    /**
     * Режим обслуживания: закрываем публичную часть, кроме заглушки, статики и админки.
     * Администратор видит сайт как обычно.
     */
    private function maintenanceBlocked(): bool
    {
        try {
            if (!\App\Repositories\SettingsLocator::get()->flag('service.maintenance')) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        foreach (['/maintenance', '/admin', '/login', '/register', '/logout', '/oauth', '/assets', '/theme.css', '/theme-asset', '/uploads', '/install.php'] as $prefix) {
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
        $secure = \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER);

        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        $debugOn = Env::debug();

        $cspScript = [];
        $cspFrame = [];
        $cspConnect = [];

        // Домены капчи разрешаем, только если она настроена и включена.
        try {
            $captchaSources = \App\Services\Security\Captcha::cspSources();
            if ($captchaSources !== []) {
                $cspScript = array_merge($cspScript, $captchaSources['script']);
                $cspFrame = array_merge($cspFrame, $captchaSources['frame']);
                $cspConnect = array_merge($cspConnect, $captchaSources['connect']);
            }
        } catch (\Throwable) {
            // Настройки недоступны — оставляем строгий CSP.
        }

        // Счётчики аналитики добавляют свои домены только когда включены.
        try {
            $analyticsSources = Analytics::cspSources();
            $cspScript = array_merge($cspScript, $analyticsSources['script']);
            $cspConnect = array_merge($cspConnect, $analyticsSources['connect']);
        } catch (\Throwable) {
            // Без аналитики CSP остаётся строгим.
        }

        // Заголовки ставим напрямую через header(): для страниц из кэша serveCached()
        // завершает запрос через exit, и отложенные заголовки Response до клиента
        // не доходят — CSP оставался бы статическим из public/index.php, без доменов капчи.
        // Сама политика — в едином App\Services\Security\Csp.
        header('Content-Security-Policy: ' . Csp::policy($debugOn, $cspScript, $cspFrame, $cspConnect));

        if ($secure) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }

        // Демо-стенд не должен попадать в поиск.
        try {
            if (\App\Repositories\SettingsLocator::get()->flag('service.demo')) {
                header('X-Robots-Tag: noindex, nofollow');
            }
        } catch (\Throwable) {
            // Настройки недоступны — заголовок просто не ставим.
        }

        // Запрет индексации: явный флаг site.noindex или любой закрытый режим.
        try {
            if (SiteAccess::noindex()) {
                header('X-Robots-Tag: noindex, nofollow');
            }
        } catch (\Throwable) {
            // Настройки недоступны — заголовок просто не ставим.
        }
    }
}
