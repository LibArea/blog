<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Models\Settings;
use App\Services\Cache\PageCache;
use App\Services\Hooks\HookManager;
use App\Services\I18n\TranslatorService;
use App\Services\System\Version;
use App\Services\Security\Gate;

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
 * (JSON-массив slug-ов). По умолчанию включены все найденные плагины,
 * пока пользователь не изменит набор.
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

    /**
     * Первые сегменты адресов, занятые ядром.
     *
     * Свой префикс маршрутов плагина не должен их перекрывать: иначе плагин
     * молча заменит `/category` или `/search` своими страницами.
     */
    private const RESERVED_PREFIXES = [
        'admin', 'plugin', 'theme-asset',
        'sitemap.xml', 'feed', 'feed.json', 'robots.txt', 'webmention',
        'maintenance', 'healthz', 'cron', 'preview', 'lang', 'search', 'archive',
        'contact', 'subscribe', 'categories', 'category', 'author', 'tag',
        'comment', 'reactions', 'login', 'logout', 'register', 'verify-email',
        'forgot', 'reset', 'account', 'notifications',
    ];

    private readonly string $pluginsPath;

    private readonly string $logFile;

    private bool $booted = false;

    /** @var array<string, array<string, mixed>> Кэш манифестов: slug => manifest. */
    private static ?array $discovered = null;

    /** @var array<int, string> Ошибки загрузки плагинов. */
    private array $errors = [];

    public function __construct(private readonly HookManager $hooks, ?string $pluginsPath = null)
    {
        $this->pluginsPath = $pluginsPath ?? dirname(__DIR__, 3) . '/plugins';
        $this->logFile = dirname(__DIR__, 3) . '/storage/logs/plugins.log';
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
                $this->error($slug, 'plugin.json не читается как JSON');

                continue;
            }

            $plugins[$slug] = $this->normalize($slug, $dir, $data);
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
     * @return array<int, array{slug:string,file:string,admin:bool}>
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
                    $this->error($slug, sprintf('префикс %s уже занят плагином %s', $prefix, $taken[$prefix]));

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
        $raw = Settings::get(self::SETTING_KEY, null);

        if ($raw === null || $raw === '') {
            // По умолчанию включены все найденные плагины.
            return array_keys($this->all());
        }

        $list = json_decode((string) $raw, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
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

        $migration = (new PluginMigrator(dirname(__DIR__, 3)))->run($slug, (string) $manifest['dir']);
        if (!$migration['ok']) {
            $this->error($slug, 'миграции не применены: ' . $migration['output']);

            return false;
        }
        if ($migration['ran']) {
            $this->log($slug, 'миграции применены');
        }

        $enabled = $this->enabled();
        if (!in_array($slug, $enabled, true)) {
            $enabled[] = $slug;
        }
        $this->saveEnabled($enabled);

        return true;
    }

    /** Выключить плагин. */
    public function deactivate(string $slug): bool
    {
        $enabled = array_values(array_filter(
            $this->enabled(),
            static fn (string $item): bool => $item !== $slug
        ));
        $this->saveEnabled($enabled);

        return true;
    }

    /**
     * Загрузить и зарегистрировать активные плагины (однократно за запрос).
     */
    public function boot(): void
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
            $this->load($manifest);
        }
    }

    /**
     * Ошибки загрузки (для отладки/админки).
     *
     * @return array<int, string>
     */
    public function errors(): array
    {
        return $this->errors;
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
     * Привести манифест к внутреннему виду и проверить секции.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalize(string $slug, string $dir, array $data): array
    {
        $incompatible = self::compatibilityError($data);
        if ($incompatible !== null) {
            $this->error($slug, $incompatible);
        }

        return [
            'slug' => $slug,
            'name' => trim((string) ($data['name'] ?? $slug)) ?: $slug,
            'version' => trim((string) ($data['version'] ?? '')),
            'description' => trim((string) ($data['description'] ?? '')),
            'author' => trim((string) ($data['author'] ?? '')),
            'class' => trim((string) ($data['class'] ?? '')),
            'file' => trim((string) ($data['file'] ?? 'plugin.php')) ?: 'plugin.php',
            'api' => self::API_VERSION,
            'requires' => is_array($data['requires'] ?? null) ? $data['requires'] : [],
            'compatible' => $incompatible === null,
            'incompatible' => $incompatible,
            'capability' => $this->normalizeCapability($slug, $data['capability'] ?? null),
            'routes' => $this->normalizeRoutes($slug, $dir, $data['routes'] ?? null),
            'assets' => $this->normalizeAssets($slug, $dir, $data['assets'] ?? null),
            'settings' => $this->normalizeSettings($slug, $dir, $data['settings'] ?? null),
            'admin_menu' => $this->normalizeAdminMenu($slug, $data['admin_menu'] ?? null),
            'dir' => $dir,
        ];
    }

    /**
     * Секция admin_menu: пункт меню админки или их список.
     *
     * Пункт — объект {label, url, icon}. URL обязан быть относительным:
     * плагин не должен утащить админа на чужой домен из внутреннего меню.
     *
     * @return array<int, array{label:string,url:string,icon:string,capability:string|null}>
     */
    private function normalizeAdminMenu(string $slug, mixed $raw): array
    {
        if ($raw === null || $raw === false || $raw === '') {
            return [];
        }

        $items = is_array($raw) && array_is_list($raw) ? $raw : [$raw];
        $menu = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                $this->error($slug, 'пункт admin_menu должен быть объектом {label, url}');

                continue;
            }

            $label = trim((string) ($item['label'] ?? ''));
            $url = trim((string) ($item['url'] ?? ''));
            $icon = trim((string) ($item['icon'] ?? ''));

            if ($label === '') {
                $this->error($slug, 'пункт admin_menu без label');

                continue;
            }

            // Только внутренние адреса: «//host» и «javascript:» отсекаются.
            if ($url === '' || !str_starts_with($url, '/') || str_starts_with($url, '//')) {
                $this->error($slug, sprintf('пункт admin_menu «%s»: url должен начинаться с «/»', $label));

                continue;
            }

            if ($icon !== '' && !preg_match('/^[a-z0-9-]+$/', $icon)) {
                $icon = '';
            }

            $menu[] = [
                'label' => $label,
                'url' => $url,
                'icon' => $icon,
                // null — наследуем право плагина; своё право пункта проверяется так же.
                'capability' => isset($item['capability']) ? $this->normalizeCapability($slug, $item['capability']) : null,
            ];
        }

        return $menu;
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
                    'label' => (string) $item['label'],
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

    /**
     * Секция routes: строка, объект {file, admin} или массив таких объектов.
     *
     * @return array<int, array{file:string,admin:bool}>
     */
    private function normalizeRoutes(string $slug, string $dir, mixed $raw): array
    {
        if ($raw === null || $raw === false || $raw === '') {
            return [];
        }

        $items = is_array($raw) && array_is_list($raw) ? $raw : [$raw];
        $routes = [];

        foreach ($items as $item) {
            $file = is_array($item) ? ($item['file'] ?? '') : $item;
            $admin = is_array($item) ? (bool) ($item['admin'] ?? false) : false;
            $prefix = is_array($item) ? $this->normalizePrefix($slug, $item['prefix'] ?? null) : null;

            if (!is_string($file) || $file === '') {
                $this->error($slug, 'секция routes без имени файла');

                continue;
            }

            $path = $dir . '/' . ltrim($file, '/');
            if (!is_file($path)) {
                $this->error($slug, sprintf('файл маршрутов %s не найден', $file));

                continue;
            }

            $routes[] = ['file' => $path, 'admin' => $admin, 'prefix' => $prefix];
        }

        return $routes;
    }

    /**
     * Право, которое требуется для админ-страницы плагина и его пункта меню.
     *
     * По умолчанию `plugin.manage` — как у раздела «Плагины». Плагин, который
     * управляет настройками сайта, объявляет `settings.manage` и не открывается
     * редактору, у которого этого права нет.
     */
    private function normalizeCapability(string $slug, mixed $raw): string
    {
        $default = 'plugin.manage';

        if (!is_string($raw) || trim($raw) === '') {
            return $default;
        }

        $capability = trim($raw);

        if (!preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $capability)) {
            $this->error($slug, sprintf('некорректное имя capability «%s», используется %s', $capability, $default));

            return $default;
        }

        if (!in_array($capability, Gate::known(), true)) {
            $this->error($slug, sprintf('capability «%s» не объявлена в config/capabilities.php, используется %s', $capability, $default));

            return $default;
        }

        return $capability;
    }
    /**
     * Префикс группы маршрутов плагина.
     *
     * null — штатный `/plugin/{slug}`. Свой префикс нужен, когда адрес должен
     * выглядеть частью сайта (`/series/...`), а не техническим путём плагина.
     * `/admin` запрещён: иначе плагин открыл бы админский URL без AdminMiddleware.
     */
    private function normalizePrefix(string $slug, mixed $raw): ?string
    {
        if ($raw === null || $raw === '' || $raw === false) {
            return null;
        }

        $prefix = '/' . trim((string) $raw, '/');

        if (strlen($prefix) > 60 || !preg_match('#^/[a-z0-9][a-z0-9-]*(/[a-z0-9][a-z0-9-]*)*$#i', $prefix)) {
            $this->error($slug, sprintf('недопустимый префикс маршрутов «%s»', (string) $raw));

            return null;
        }

        $first = explode('/', trim($prefix, '/'))[0];

        if (in_array($first, self::RESERVED_PREFIXES, true)) {
            $this->error($slug, sprintf('префикс %s занят ядром', $prefix));

            return null;
        }

        return $prefix;
    }

    /** Секция assets: имя папки со статикой. */
    private function normalizeAssets(string $slug, string $dir, mixed $raw): ?string
    {
        if ($raw === null || $raw === false) {
            return null;
        }

        $folder = is_string($raw) ? trim($raw, '/') : 'assets';
        if ($folder === '') {
            return null;
        }

        // glob отдаёт путь со смешанными разделителями, realpath — с системными:
        // сравниваем уже нормализованные пути, иначе проверка вложенности врёт.
        $base = realpath($dir) ?: $dir;
        $path = realpath($base . DIRECTORY_SEPARATOR . $folder);
        if ($path === false || !is_dir($path) || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            $this->error($slug, sprintf('папка статики %s не найдена', $folder));

            return null;
        }

        return $folder;
    }

    /**
     * Есть ли шаблон плагина: ищем в `templates/`, затем в корне.
     *
     * Путь в манифесте всегда пишется от корня шаблонов (`settings.twig`),
     * поэтому старые плагины с шаблоном в корне продолжают работать.
     */
    private function templateExists(string $dir, string $template): bool
    {
        return is_file($dir . '/templates/' . ltrim($template, '/'))
            || is_file($dir . '/' . ltrim($template, '/'));
    }

    /**
     * Секция settings: шаблон формы и описание полей.
     *
     * @return array{template:?string,fields:array<string,array<string,mixed>>}|null
     */
    private function normalizeSettings(string $slug, string $dir, mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        $template = isset($raw['template']) && is_string($raw['template']) && $raw['template'] !== ''
            ? trim($raw['template'])
            : null;

        if ($template !== null) {
            // Имя хранится от корня namespace шаблонов: «templates/» — лишний префикс.
            $template = (string) preg_replace('#^\.?/?templates/#i', '', ltrim($template, '/'));
        }

        if ($template !== null && !$this->templateExists($dir, $template)) {
            $this->error($slug, sprintf('шаблон настроек %s не найден', $template));
            $template = null;
        }

        $fields = [];
        foreach ((array) ($raw['fields'] ?? []) as $name => $field) {
            $name = (string) $name;
            if ($name === '' || !preg_match('/^[a-z0-9_]+$/i', $name) || !is_array($field)) {
                $this->error($slug, sprintf('некорректное поле настроек «%s»', $name));

                continue;
            }

            $type = (string) ($field['type'] ?? 'string');
            if (!in_array($type, self::FIELD_TYPES, true)) {
                $this->error($slug, sprintf('поле «%s»: неизвестный тип %s', $name, $type));
                $type = 'string';
            }

            $options = [];
            if ($type === 'select') {
                foreach ((array) ($field['options'] ?? []) as $key => $label) {
                    $options[(string) $key] = (string) $label;
                }
                if ($options === []) {
                    $this->error($slug, sprintf('поле «%s»: для select нужны options', $name));
                }
            }

            $fields[$name] = [
                'type' => $type,
                'label' => trim((string) ($field['label'] ?? $name)) ?: $name,
                'help' => trim((string) ($field['help'] ?? '')),
                'default' => $this->castField($type, $field['default'] ?? null),
                'min' => isset($field['min']) ? (int) $field['min'] : null,
                'max' => isset($field['max']) ? (int) $field['max'] : null,
                'options' => $options,
            ];
        }

        if ($template === null && $fields === []) {
            $this->error($slug, 'секция settings пуста: нет ни шаблона, ни полей');

            return null;
        }

        return ['template' => $template, 'fields' => $fields];
    }

    /** Привести значение поля к его типу для значения по умолчанию. */
    private function castField(string $type, mixed $value): mixed
    {
        return match ($type) {
            'int' => (int) $value,
            'bool' => (bool) $value,
            default => is_scalar($value) ? (string) $value : '',
        };
    }

    /** @param array<string, mixed> $manifest */
    private function load(array $manifest): void
    {
        // Несовместимый плагин виден в списке с ошибкой, но не исполняется.
        if (($manifest['compatible'] ?? true) === false) {
            return;
        }

        $file = $manifest['dir'] . '/' . $manifest['file'];

        if (!is_file($file)) {
            $this->error($manifest['slug'], TranslatorService::instance()->t('admin.plugin_err_file', ['slug' => $manifest['slug'], 'file' => $manifest['file']]));

            return;
        }

        if (str_starts_with((string) file_get_contents($file, false, null, 0, 3), "\xEF\xBB\xBF")) {
            $this->error($manifest['slug'], 'файл ' . $manifest['file'] . ' начинается с BOM — удалите BOM, иначе PHP не выполнит его');

            return;
        }

        // Автозагрузка классов плагина: пространство имён из манифеста
        // (Plugins\AiAssistant\Plugin) закрепляется за его папкой.
        $this->registerAutoload($manifest['class'], $manifest['dir']);

        try {
            require_once $file;

            $class = $manifest['class'];
            if ($class === '' || !class_exists($class)) {
                $this->errors[] = TranslatorService::instance()->t('admin.plugin_err_class', ['slug' => $manifest['slug']]);
                return;
            }

            if (!is_subclass_of($class, AbstractPlugin::class)) {
                $this->errors[] = TranslatorService::instance()->t('admin.plugin_err_abstract', ['slug' => $manifest['slug']]);
                return;
            }

            /** @var AbstractPlugin $plugin */
            $plugin = new $class($this->hooks);
            $plugin->setMeta($manifest);
            $plugin->register();
        } catch (\Throwable $e) {
            $this->error($manifest['slug'], $e->getMessage());
        }
    }

    /** Зарегистрировать PSR-4-подобную автозагрузку классов плагина. */
    private function registerAutoload(string $class, string $dir): void
    {
        $pos = strrpos($class, '\\');
        if ($pos === false) {
            return;
        }

        $prefix = substr($class, 0, $pos + 1);

        spl_autoload_register(static function (string $name) use ($prefix, $dir): void {
            if (!str_starts_with($name, $prefix)) {
                return;
            }

            $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($name, strlen($prefix)));
            $path = $dir . DIRECTORY_SEPARATOR . $relative . '.php';

            if (is_file($path)) {
                require_once $path;
            }
        });
    }

    /** @param array<int, string> $slugs */
    private function saveEnabled(array $slugs): void
    {
        $encoded = json_encode(array_values(array_unique($slugs)), JSON_UNESCAPED_UNICODE);

        Settings::set(self::SETTING_KEY, is_string($encoded) ? $encoded : '[]');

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
        if (is_file($file)) {
            @touch($file);
        }
    }

    /** Записать событие плагина в лог. */
    private function log(string $slug, string $message): void
    {
        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        @file_put_contents(
            $this->logFile,
            sprintf("[%s] %s: %s\n", date('Y-m-d H:i:s'), $slug, $message),
            FILE_APPEND | LOCK_EX
        );
    }
    /** Записать ошибку плагина в админку и в лог. */
    private function error(string $slug, string $message): void
    {
        $this->errors[] = sprintf('%s: %s', $slug, $message);

        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        @file_put_contents(
            $this->logFile,
            sprintf("[%s] %s: %s\n", date('Y-m-d H:i:s'), $slug, $message),
            FILE_APPEND | LOCK_EX
        );
    }
}
