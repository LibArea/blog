<?php

declare(strict_types=1);

namespace App\Bootstrap\Events;

use App\Bootstrap\Env;
use App\Services\Hooks\Hooks;
use App\Services\Analytics\Analytics;
use App\Services\Analytics\EntryViews;
use App\Services\Consent\Consent;
use App\Services\Seo\IndexNow;
use App\Services\Access\SiteAccess;
use App\Services\Cache\PageCache;
use App\Services\Maintenance\Maintenance;
use App\Services\Security\Csrf;
use App\Services\Security\CsrfGuard;
use App\Services\Security\ResponseHeaders;
use App\Services\I18n\TranslatorService;
use App\Services\System\WriteGate;
use Hleb\Base\Event;
use Hleb\Constructor\Attributes\Dependency;
use Hleb\Static\Response;

#[Dependency]
final class ControllerEvent extends Event
{
    private bool $pageCacheContextReady = false;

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
        $requestPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $isWrite = ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || str_starts_with($requestPath, '/cron/');
        if ($isWrite && !WriteGate::acquireShared(dirname(__DIR__, 3))) {
            Response::setHeader('Retry-After', '30');
            Response::set(TranslatorService::instance()->t('error.service_updating'), 503);

            return false;
        }

        $csrf = new CsrfGuard();
        if ($csrf->required() && !$csrf->passed()) {
            $this->rejectCsrf($csrf);

            return false;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
            && !$this->invalidatesPrecisely()
            && !$this->leavesPageCacheIntact()
        ) {
            PageCache::flush();
        }

        $this->container->plugins()->boot($this->container);

        // Шорткод [donate] в тексте страницы: кнопка поддержки проекта.
        $this->container->hooks()->addFilter(
            Hooks::SHORTCODE_PREFIX . 'donate',
            static fn (mixed $value, array $attrs = [], array $post = []): string
                => (new \App\Services\Content\DonateShortcode())->render($attrs, $post)
        );

        // IndexNow: уведомляем Яндекс и Bing при изменении опубликованных записей.
        $indexNow = $this->container->indexNow();
        $this->container->hooks()->addAction(Hooks::ENTRY_SAVED, static function (int $id, array $data = [], bool $isNew = false) use ($indexNow): void {
            $indexNow->notifyPostSaved($id);
        });
        $this->container->hooks()->addAction(Hooks::ENTRY_DELETED, static function (int $id) use ($indexNow): void {
            $indexNow->notifyPostDeleted($id);
        });

        // Баннер согласия идёт раньше аналитики: consent.js должен успеть
        // определить настройки до загрузки счётчиков.
        $consent = $this->container->consent();
        $this->container->hooks()->addAction(Hooks::HEAD_END, static function () use ($consent): void {
            echo $consent->head();
        });
        // Аналитика выводится в стандартную точку head.end, которую вызывают темы.
        $analytics = $this->container->analytics();
        $this->container->hooks()->addAction(Hooks::HEAD_END, static function () use ($analytics): void {
            echo $analytics->head();
        });

        if ($this->maintenanceBlocked()) {
            $this->container->appRedirect()->to(route('maintenance'));
        }

        if ($this->enforceSiteAccess()) {
            return false;
        }

        if (PageCache::allowed()) {
            $this->preparePageCacheContext();
            $key = PageCache::key();
            $cached = PageCache::read($key);
            if ($cached !== null) {
                $postId = PageCache::postIdFor($key);
                if ($postId !== null) {
                    $this->container->entryViews()->record($postId);
                }
                $this->serveCached($cached);
            }
        }

        return $arguments;
    }

    /** Отказ без CSRF: JSON для AJAX, возврат на исходную страницу для форм. */
    private function rejectCsrf(CsrfGuard $csrf): void
    {
        $message = TranslatorService::instance()->t('error.session_short');

        $this->container->appSession()->setFlash('admin_error', $message);

        if ($csrf->isAjaxRequest()) {
            Response::setHeader('Content-Type', 'application/json; charset=utf-8');
            // Тело только через ответ HLEB: echo до отправки статуса сбрасывает
            // заголовки при output_buffering=0 и отказ превращается в 200.
            Response::set(
                (string) json_encode(['success' => 0, 'message' => $message], JSON_UNESCAPED_UNICODE),
                403
            );

            return;
        }

        $this->container->appRedirect()->to($csrf->returnPath());
    }
    /**
     * После вызова контроллера: заголовки безопасности и сохранение
     * анонимной HTML-страницы в кэш.
     */
    public function after(string $class, string $method, mixed &$result): void
    {
        ResponseHeaders::apply();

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
            $this->preparePageCacheContext();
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
            $this->container->maintenanceService()->scheduleAfterResponse();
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

        ResponseHeaders::apply();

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
     * Передать PageCache тему, отпечаток её CSS и признак персонального
     * представления гостя. Кэш сам к контейнеру и настройкам не обращается.
     */
    private function preparePageCacheContext(): void
    {
        if ($this->pageCacheContextReady) {
            return;
        }
        $this->pageCacheContextReady = true;

        $themes = $this->container->themes();
        $theme = $themes->active();
        $themeCss = '';
        foreach ($themes->chain($theme) as $slug) {
            $files = glob($themes->path($slug) . '/assets/*.css') ?: [];
            sort($files);
            foreach ($files as $file) {
                $themeCss .= '|' . $slug . '/' . basename($file) . ':' . (int) @filemtime($file);
            }
        }
        $sharedCss = dirname(__DIR__, 3) . '/public/assets/css/theme-base.css';
        if (is_file($sharedCss)) {
            $themeCss .= '|theme-base:' . (int) @filemtime($sharedCss);
        }

        $actor = '';
        try {
            if (\App\Services\Reactions\ReactionSettings::enabled('post')
                || \App\Services\Reactions\ReactionSettings::enabled('comment')) {
                $actor = \App\Services\Reactions\ActorKey::forVisitor(null);
            }
        } catch (\Throwable) {
            // Вне запроса/БД ключ остаётся общим.
        }

        PageCache::setContext($theme, $themeCss, $actor);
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
        return preg_match('~^/admin/(?:entries|type/[a-z0-9._-]+)/\d+/autosave$~i', $path) === 1;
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
        if (!$this->container->siteAccess()->blocks($path, false)) {
            return false;
        }

        $authenticated = false;

        try {
            $auth = $this->container->auth();
            $authenticated = $auth->check();
        } catch (\Throwable) {
            $authenticated = false;
        }

        if (!$this->container->siteAccess()->blocks($path, $authenticated)) {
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

        $this->container->appRedirect()->to($this->container->siteAccess()->mode() === SiteAccess::MODE_PASSWORD ? route('site.access') : route('login'));

        return true;
    }

    /**
     * Режим обслуживания: закрываем публичную часть, кроме заглушки, статики и админки.
     * Администратор видит сайт как обычно.
     */
    private function maintenanceBlocked(): bool
    {
        try {
            if (!$this->container->typedSettings()->flag('service.maintenance')) {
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
            $auth = $this->container->auth();
            $user = $auth->user();

            return $user === null || !$this->container->user()->isAdmin($user);
        } catch (\Throwable) {
            return false;
        }
    }

}
