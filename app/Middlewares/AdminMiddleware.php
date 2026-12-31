<?php

declare(strict_types=1);

namespace App\Middlewares;

use App\Services\Content\EntryTypesService;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Gate;
use Hleb\Base\Middleware;
use Hleb\Http403ForbiddenException;

/**
 * Доступ в админ-панель.
 *
 * Администратор видит все разделы. Остальные роли допускаются только к
 * разделам, для которых у них есть соответствующая capability (см.
 * config/capabilities.php): модератор — комментарии, редактор — контент.
 * Неизвестный путь или роль без права — редирект на доступный раздел
 * либо 403 при прямом заходе.
 *
 * Важно: HLEB2 выводит возвращаемое значение метода-middleware как контент.
 * Поэтому при успехе метод НЕ должен ничего возвращать (иначе в ответ
 * попадёт строка "1"). Прерывание доступа — redirect + return false.
 */
final class AdminMiddleware extends Middleware
{
    /**
     * Сопоставление префикса пути админ-панели и capabilities, которой
     * он требует. Более общие пути стоят раньше: проверяется по префиксу.
     *
     * Разделы контента сюда не входят: их право берётся из объявления типа
     * (`TYPE_PATHS`), чтобы тип мог требовать своё право.
     *
     * Ключ — префикс пути (без /admin). Порядок важен: `/entries` проверится
     * раньше `/entries/revisions`.
     *
     * @var array<string, string>
     */
    private const PATH_CAPABILITIES = [
        '/comments' => 'comment.moderate',
        '/media' => 'media.manage',
        '/categories' => 'taxonomy.manage',
        '/tags' => 'taxonomy.manage',
        '/menu' => 'menu.manage',
        '/plugins' => 'plugin.manage',
        '/themes' => 'theme.manage',
        '/webmentions' => 'webmention.moderate',
        '/messages' => 'message.manage',
        '/payments' => 'payment.manage',
        '/users' => 'user.manage',
        '/settings' => 'settings.manage',
        '/audit' => 'audit.view',
        '/import' => 'import.run',
        '/content' => 'settings.manage',
        '/status' => 'system.manage',
        // Корень админки — это список постов. Раньше здесь требовались права
        // настроек, и редактор получал 403 на главной странице панели.
        '/' => 'content.edit',
    ];

    /**
     * Разделы контента: право берётся из объявления типа, а не из константы.
     * Тип с собственным правом (`review.manage`) закрывает свой раздел им же.
     *
     * @var array<string, string>
     */
    private const TYPE_PATHS = [
        '/entries' => 'post',
        '/pages' => 'page',
        '/questions' => 'question',
    ];

    /** Подсказки поля «Соавторы»: доступны тем, кто может редактировать записи. */
    private const COAUTHOR_SUGGEST_PATH = '/coauthors/suggest';

    /** Карта прав на пути, собранная один раз за запрос. */
    /** @var array<string, string>|null */
    private ?array $pathCapabilitiesCache = null;

    public function index(): mixed
    {
        $auth = $this->container->auth();

        if (!$auth->check()) {
            $this->container->appRedirect()->to(route('login'));

            return false;
        }

        $id = $auth->id();
        if ($id === null) {
            $this->container->appRedirect()->to(route('login'));

            return false;
        }

        $path = rtrim((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'), '/');
        $adminPath = str_starts_with($path, '/admin') ? substr($path, 6) : '/';
        if ($adminPath === '') {
            $adminPath = '/';
        }

        if (!$this->pathAllowed($adminPath, $id)) {
            // Корень панели — не чужой раздел, а общая точка входа: уводим туда,
            // где у роли действительно есть права. Иначе редактор без прав на
            // настройки получал бы 403 прямо на входе в админку.
            $target = $this->firstAllowedPath($id);

            if ($adminPath !== '/' && $this->isDirectHit($adminPath)) {
                throw new Http403ForbiddenException('Доступ запрещён');
            }

            $this->container->appRedirect()->to($target ?? route('admin.comments.index'));

            return false;
        }

        return null;
    }

    /**
     * Карта «путь → право»: разделы контента берут право из типа, остальные —
     * из PATH_CAPABILITIES. Динамические (кастомные) типы с собственным
     * admin_url добавляются своими путями, чтобы раздел закрывался правом
     * своего типа, а не только через `/type/{slug}`.
     *
     * @return array<string, string>
     */
    private static function buildPathCapabilities(EntryTypesService $types): array
    {
        $map = [];

        foreach (self::TYPE_PATHS as $prefix => $type) {
            $map[$prefix] = $types->capability($type);
        }

        // Кастомные типы (из конфига или плагинов) со своим разделом админки:
        // путь закрываем правом самого типа.
        foreach ($types->adminTypes() as $type => $config) {
            $url = (string) ($config['admin_url'] ?? '');
            if ($url !== '' && str_starts_with($url, '/admin')) {
                $path = ltrim(substr($url, strlen('/admin')), '/');
                if ($path !== '') {
                    $map['/' . $path] = $types->capability($type);
                }
            }
        }

        return $map + self::PATH_CAPABILITIES;
    }

    /** @return array<string, string> */
    private function pathCapabilities(): array
    {
        return $this->pathCapabilitiesCache ??= self::buildPathCapabilities($this->container->entryTypes());
    }

    /** Тип из пути /type/{type}, если он обслуживается универсальной админкой. */
    private static function typeFromPath(string $adminPath, EntryTypesService $types): ?string
    {
        if (!preg_match('#^/type/([a-z0-9][a-z0-9_-]{0,31})(?:/|$)#', $adminPath, $match)) {
            return null;
        }

        $type = $match[1];

        return isset($types->adminTypes()[$type]) ? $type : null;
    }

    /** Право для пути админки (без /admin); null — путь неизвестен. */
    public static function capabilityForPath(string $adminPath, EntryTypesService $types): ?string
    {
        $type = self::typeFromPath($adminPath, $types);
        if ($type !== null) {
            return $types->capability($type);
        }

        foreach (self::buildPathCapabilities($types) as $prefix => $cap) {
            if ($prefix === '/') {
                continue;
            }

            if ($adminPath === $prefix || str_starts_with($adminPath, $prefix . '/')) {
                return $cap;
            }
        }

        return null;
    }
    /**
     * Первый раздел панели, доступный роли. Порядок — как в карте прав,
     * поэтому редактор попадает в посты, модератор — в комментарии.
     */
    private function firstAllowedPath(int $userId): ?string
    {
        // Разделы контента доступны и по праву создания своих записей.
        foreach (self::TYPE_PATHS as $prefix => $type) {
            if ($this->container->contentPolicy()->canCreateType($type, $userId)) {
                return '/admin' . $prefix;
            }
        }

        // Модератор раздела попадает в общий список записей: контроллер
        // отфильтрует его по модерируемым категориям и своим записям.
        if ($this->container->contentPolicy()->moderatedCategoryIds($userId) !== []) {
            return '/admin/entries';
        }

        // Право content.create уже проверено выше на встроенных разделах:
        // если бы оно было, цикл вернул бы путь на первом же типе.
        foreach ($this->container->entryTypes()->adminTypes() as $type => $config) {
            if ($this->container->contentPolicy()->canManageType($type, $userId)) {
                return '/admin/type/' . $type;
            }
        }

        foreach ($this->pathCapabilities() as $prefix => $cap) {
            if ($prefix === '/' || isset(self::TYPE_PATHS[$prefix])) {
                continue;
            }

            if ($this->container->gate()->allows($userId, $cap)) {
                return '/admin' . $prefix;
            }
        }

        return null;
    }

    /** Путь подходит, если у пользователя есть capability для любого его префикса. */
    private function pathAllowed(string $adminPath, int $userId): bool
    {
        // Главная панели — обзор: её видят все роли, у которых есть хоть один
        // административный раздел. Список записей живёт отдельно, в /admin/entries.
        if ($adminPath === '/') {
            return $this->anyAdminRight($userId);
        }

        if ($adminPath === self::COAUTHOR_SUGGEST_PATH) {
            return $this->hasContentSection($userId);
        }

        $dynamicType = self::typeFromPath($adminPath, $this->container->entryTypes());
        if ($dynamicType !== null) {
            return $this->container->contentPolicy()->canAccessTypeSection($dynamicType, $userId);
        }

        // Раздел контента: право типа, право на создание своих записей или
        // модератор раздела (конкретные записи проверит контроллер).
        foreach (self::TYPE_PATHS as $prefix => $type) {
            if ($adminPath === $prefix || str_starts_with($adminPath, $prefix . '/')) {
                return $this->container->contentPolicy()->canAccessTypeSection($type, $userId);
            }
        }

        // Авторам с media.upload доступны только пикер и загрузка в редакторе;
        // полная библиотека /media и операции с файлами требуют media.manage.
        if ($adminPath === '/media/picker' || $adminPath === '/media/upload') {
            return $this->container->gate()->allows($userId, 'media.manage') || $this->container->gate()->allows($userId, 'media.upload');
        }

        $capability = self::capabilityForPath($adminPath, $this->container->entryTypes());

        // Неизвестный путь: считаем требующим прав настроек (безопасный дефолт).
        return $this->container->gate()->allows($userId, $capability ?? 'settings.manage');
    }

    /** Есть ли у роли доступ к контентным разделам (свои записи или модерация). */
    private function hasContentSection(int $userId): bool
    {
        if ($this->container->contentPolicy()->moderatedCategoryIds($userId) !== []) {
            return true;
        }

        foreach (self::TYPE_PATHS as $type) {
            if ($this->container->contentPolicy()->canCreateType($type, $userId)) {
                return true;
            }
        }

        foreach ($this->container->entryTypes()->adminTypes() as $type => $config) {
            if ($this->container->contentPolicy()->canCreateType($type, $userId)) {
                return true;
            }
        }

        return false;
    }

    /** Есть ли у роли хоть один административный раздел. */
    private function anyAdminRight(int $userId): bool
    {
        if ($this->container->contentPolicy()->moderatedCategoryIds($userId) !== []) {
            return true;
        }

        foreach ($this->container->entryTypes()->adminTypes() as $type => $config) {
            if ($this->container->contentPolicy()->canCreateType($type, $userId)) {
                return true;
            }
        }

        foreach (self::TYPE_PATHS as $type) {
            if ($this->container->contentPolicy()->canCreateType($type, $userId)) {
                return true;
            }
        }

        foreach ($this->pathCapabilities() as $prefix => $cap) {
            if ($prefix !== '/' && !isset(self::TYPE_PATHS[$prefix]) && $this->container->gate()->allows($userId, $cap)) {
                return true;
            }
        }

        return false;
    }

    /** Прямой заход в раздел (не редирект с корня). */
    private function isDirectHit(string $adminPath): bool
    {
        if ($adminPath === self::COAUTHOR_SUGGEST_PATH) {
            return true;
        }

        foreach ($this->pathCapabilities() as $prefix => $cap) {
            if ($adminPath === $prefix || str_starts_with($adminPath, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
