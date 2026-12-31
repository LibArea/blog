<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Bootstrap\ContainerInterface;
use App\Services\Cache\PageCache;
use App\Services\Hooks\HookManager;
use App\Services\Hooks\Hooks;
use App\Services\Settings\TypedSettings;
use App\Services\System\Version;

/**
 * Менеджер плагинов.
 *
 * Плагины лежат в корневой папке `plugins/{slug}/`. Каждый содержит манифест
 * `plugin.json`:
 *
 *   {
 *     "name": "Название",
 *     "version": "1.0.0",
 *     "api": 1,                                 // версия API плагинов
 *     "description": "Описание",
 *     "author": "Автор",
 *     "class": "Plugins\\Slug\\Plugin",          // FQCN класса плагина
 *     "file": "plugin.php",                     // файл с классом
 *     "routes": "routes.php",                   // или {"file": "...", "admin": true}
 *     "assets": "assets",                       // папка со статикой
 *     "settings": {                             // страница настроек
 *       "template": "settings.twig",            // необязательно
 *       "fields": {
 *         "model": {"type": "string", "label": "Модель", "default": ""},
 *         "limit": {"type": "int", "label": "Лимит", "default": 2000, "min": 100, "max": 8000},
 *         "on":    {"type": "bool", "label": "Включено", "default": true}
 *       }
 *     }
 *   }
 *
 * Список включённых плагинов хранится в настройке `plugins.enabled`
 * (JSON-массив slug-ов). Пока список пуст, не активен ни один плагин:
 * найденный на диске плагин включается только явно (активация запускает
 * миграции и регистрирует маршруты). При установке мастер записывает в список
 * встроенные плагины.
 *
 * Разбор манифеста — ManifestNormalizer, загрузка классов — PluginLoader,
 * журнал — PluginLog.
 */
final class PluginManager
{
    public const SETTING_KEY = 'plugins.enabled';

    /** Версия API плагинов (semver): major меняет контракт, minor добавляет. */
    public const API_VERSION = '1.0.0';

    /** Версия схемы манифеста, которую понимает ядро. */
    public const MANIFEST_VERSION = 1;

    /** Прежнее числовое поле `api`: читается как `>=N.0 <N+1`. */
    public const API = 1;

    /** Типы полей настроек плагина. */
    public const FIELD_TYPES = ['string', 'text', 'int', 'bool', 'select'];

    private readonly string $pluginsPath;

    private readonly PluginLog $log;

    private readonly ManifestNormalizer $normalizer;

    private readonly PluginLoader $loader;

    private bool $booted = false;

    /** @var array<string, array<string, mixed>> Кэш манифестов: slug => manifest. */
    private static ?array $discovered = null;

    public function __construct(
        private readonly HookManager $hooks,
        private readonly TypedSettings $settings,
        ?string $pluginsPath = null,
        ?PluginLog $log = null,
    ) {
        $this->pluginsPath = $pluginsPath ?? dirname(__DIR__, 3) . '/plugins';
        $this->log = $log ?? new PluginLog(PluginLog::defaultFile());
        $this->normalizer = new ManifestNormalizer($this->log);
        $this->loader = new PluginLoader($this->hooks, $this->log);
    }

    /** Сбросить кэш найденных плагинов: нужен после установки нового из ZIP. */
    public static function forgetDiscovered(): void
    {
        self::$discovered = null;
    }

    /**
     * Все найденные плагины (slug => манифест).
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        if (self::$discovered !== null) {
            return self::$discovered;
        }

        $plugins = [];

        foreach (glob($this->pluginsPath . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $slug = basename($dir);
            $manifestFile = $dir . '/plugin.json';

            if (!is_file($manifestFile)) {
                continue;
            }

            // BOM в начале файла ломает json_decode — типичная беда редакторов на Windows.
            $raw = (string) file_get_contents($manifestFile);
            if (str_starts_with($raw, "\xEF\xBB\xBF")) {
                $raw = substr($raw, 3);
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                $this->log->error($slug, 'plugin.json не читается как JSON');

                continue;
            }

            $plugins[$slug] = $this->normalizer->normalize($slug, $dir, $data);
        }

        uasort($plugins, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));

        return self::$discovered = $plugins;
    }

    /**
     * Манифест одного плагина или null, если он не найден.
     *
     * @return array<string, mixed>|null
     */
    public function manifest(string $slug): ?array
    {
        return $this->all()[$slug] ?? null;
    }

    /**
     * Группы маршрутов активных плагинов.
     *
     * @return array<int, array{slug:string,file:string,admin:bool,prefix:?string}>
     */
    public function routeGroups(): array
    {
        $groups = [];
        $taken = [];

        foreach ($this->enabled() as $slug) {
            $manifest = $this->all()[$slug] ?? null;
            if ($manifest === null || ($manifest['compatible'] ?? true) === false) {
                continue;
            }
            foreach ($manifest['routes'] ?? [] as $route) {
                if (!is_file($route['file'])) {
                    continue;
                }

                $prefix = (string) ($route['prefix'] ?? '') ?: '/plugin/' . $slug;

                // Два плагина с одним префиксом молча перекрыли бы друг друга.
                if (isset($taken[$prefix])) {
                    $this->log->error($slug, sprintf('префикс %s уже занят плагином %s', $prefix, $taken[$prefix]));

                    continue;
                }
                $taken[$prefix] = $slug;

                $groups[] = [
                    'slug' => $slug,
                    'file' => $route['file'],
                    'admin' => (bool) $route['admin'],
                    'prefix' => $route['prefix'] ?? null,
                ];
            }
        }

        return $groups;
    }

    /**
     * Список включённых slug-ов.
     *
     * @return array<int, string>
     */
    public function enabled(): array
    {
        try {
            $raw = $this->settings->get(self::SETTING_KEY, null);
        } catch (\Throwable) {
            // БД недоступна (например, сборка кэша маршрутов в консоли):
            // берём последний сохранённый список, а не роняем весь сайт.
            return self::readEnabledCache();
        }

        if ($raw === null || $raw === '') {
            return [];
        }

        $list = json_decode((string) $raw, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** Файл-подстраховка списка включённых плагинов на случай недоступной БД. */
    private static function enabledCacheFile(): string
    {
        return dirname(__DIR__, 3) . '/storage/cache/plugins-enabled.json';
    }

    /** @return list<string> */
    private static function readEnabledCache(): array
    {
        $file = self::enabledCacheFile();
        if (!is_file($file)) {
            return [];
        }

        $list = json_decode((string) @file_get_contents($file), true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** @param list<string> $slugs */
    private static function writeEnabledCache(array $slugs): void
    {
        $file = self::enabledCacheFile();
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }

        $encoded = json_encode(array_values(array_unique($slugs)), JSON_UNESCAPED_UNICODE);
        if (is_string($encoded)) {
            @file_put_contents($file, $encoded, LOCK_EX);
        }
    }

    public function isActive(string $slug): bool
    {
        return isset($this->all()[$slug]) && in_array($slug, $this->enabled(), true);
    }

    /** Включить плагин: сначала миграции, потом регистрация маршрутов и хуков. */
    public function activate(string $slug): bool
    {
        $manifest = $this->all()[$slug] ?? null;
        if ($manifest === null) {
            return false;
        }
        if (($manifest['compatible'] ?? true) === false) {
            $this->log->error($slug, (string) ($manifest['incompatible'] ?? 'плагин несовместим с этой версией ядра'));

            return false;
        }

        $migration = (new PluginMigrator(dirname(__DIR__, 3)))->run($slug, (string) $manifest['dir']);
        if (!$migration['ok']) {
            $this->log->error($slug, 'миграции не применены: ' . $migration['output']);

            return false;
        }
        if ($migration['ran']) {
            $this->log->log($slug, 'миграции применены');
        }

        $enabled = $this->enabled();
        $alreadyEnabled = in_array($slug, $enabled, true);
        if (!$alreadyEnabled) {
            $enabled[] = $slug;
        }
        $this->saveEnabled($enabled);

        if (!$alreadyEnabled) {
            $this->hooks->doAction(Hooks::PLUGIN_ACTIVATED, $slug, $manifest);
        }

        return true;
    }

    /** Выключить плагин. */
    public function deactivate(string $slug): bool
    {
        $wasEnabled = in_array($slug, $this->enabled(), true);
        $manifest = $this->all()[$slug] ?? null;

        $enabled = array_values(array_filter(
            $this->enabled(),
            static fn (string $item): bool => $item !== $slug
        ));
        $this->saveEnabled($enabled);

        if ($wasEnabled) {
            $this->hooks->doAction(Hooks::PLUGIN_DEACTIVATED, $slug, $manifest ?? []);
        }

        return true;
    }

    /**
     * Загрузить и зарегистрировать активные плагины (однократно за запрос).
     */
    public function boot(?ContainerInterface $container = null): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        foreach ($this->enabled() as $slug) {
            $manifest = $this->all()[$slug] ?? null;
            if ($manifest === null) {
                continue;
            }
            $this->loader->load($manifest, $container);
        }
    }

    /**
     * Ошибки загрузки (для отладки/админки).
     *
     * @return array<int, string>
     */
    public function errors(): array
    {
        return $this->log->errors();
    }

    /** Проверить совместимость плагина в каталоге до запуска его схемы. */
    public static function isDirectoryCompatible(string $dir): bool
    {
        $file = rtrim($dir, '/\\') . '/plugin.json';
        if (!is_file($file)) {
            return true;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return false;
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return false;
        }

        return self::compatibilityError($data) === null;
    }

    /**
     * Проверить версию схемы манифеста и требования плагина к API и ядру.
     *
     * @param array<string, mixed> $data
     * @return string|null текст ошибки или null
     */
    public static function compatibilityError(array $data): ?string
    {
        $schema = (int) ($data['manifest'] ?? self::MANIFEST_VERSION);
        if ($schema > self::MANIFEST_VERSION) {
            return sprintf(
                'манифест версии %d не поддерживается (ядро понимает %d)',
                $schema,
                self::MANIFEST_VERSION
            );
        }

        $requires = is_array($data['requires'] ?? null) ? $data['requires'] : [];

        $api = trim((string) ($requires['api'] ?? ''));
        if ($api === '' && isset($data['api'])) {
            $legacy = max(1, (int) $data['api']);
            $api = '>=' . $legacy . '.0 <' . ($legacy + 1) . '.0';
        }

        if ($api !== '' && !PluginSemver::satisfies(self::API_VERSION, $api)) {
            return sprintf('плагин требует API %s, ядро поддерживает %s', $api, self::API_VERSION);
        }

        $app = trim((string) ($requires['app'] ?? ''));
        if ($app !== '' && !PluginSemver::satisfies(Version::current(), $app)) {
            return sprintf('плагин требует версию приложения %s, установлена %s', $app, Version::current());
        }

        return null;
    }

    /**
     * Пункты админ-меню активных плагинов.
     *
     * @return array<int, array{label:string,url:string,icon:string,slug:string,capability:string,active:bool}>
     */
    public function adminMenu(string $currentPath = '/'): array
    {
        $menu = [];
        $path = $currentPath !== '' ? $currentPath : '/';

        foreach ($this->enabled() as $slug) {
            $manifest = $this->all()[$slug] ?? null;
            if ($manifest === null || ($manifest['compatible'] ?? true) === false) {
                continue;
            }

            $items = $manifest['admin_menu'] ?? [];

            if (!is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                $url = (string) ($item['url'] ?? '');
                $itemPath = (string) (parse_url($url, PHP_URL_PATH) ?: $url);

                $menu[] = [
                    'label' => PluginText::translate($slug, (string) $item['label']),
                    'url' => $url,
                    'icon' => (string) $item['icon'],
                    'slug' => $slug,
                    'capability' => (string) ($item['capability'] ?: ($manifest['capability'] ?? 'plugin.manage')),
                    'active' => $itemPath !== '/' && str_starts_with($path, $itemPath),
                ];
            }
        }

        return $menu;
    }

    /** @param array<int, string> $slugs */
    private function saveEnabled(array $slugs): void
    {
        $encoded = json_encode(array_values(array_unique($slugs)), JSON_UNESCAPED_UNICODE);

        $this->settings->set(self::SETTING_KEY, is_string($encoded) ? $encoded : '[]');
        self::writeEnabledCache($slugs);

        // Включение плагина может менять главную (ленты), меню и шаблоны:
        // старый HTML не должен пережить переключение до истечения TTL.
        PageCache::flush();

        // Маршруты плагинов собираются из этого списка: без обновления
        // кеша включённый плагин не начнёт отвечать на свои адреса.
        $this->refreshRoutes();
    }

    /** Пометить маршруты устаревшими (HLEB пересоберёт их на следующем запросе). */
    private function refreshRoutes(): void
    {
        $file = dirname(__DIR__, 3) . '/routes/plugins.php';
        if (!is_file($file)) {
            return;
        }

        // HLEB сравнивает filemtime с временем сборки кеша строго больше:
        // обычный touch() в ту же секунду кеш не обновит, поэтому сдвигаем
        // метку времени вперёд, чтобы следующий запрос гарантированно
        // пересобрал маршруты.
        $next = max(time() + 1, (int) @filemtime($file) + 1);
        @touch($file, $next);
    }
}
