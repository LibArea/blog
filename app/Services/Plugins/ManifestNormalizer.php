<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Services\Security\Gate;

/**
 * Разбор и проверка секций `plugin.json`.
 *
 * Класс отвечает только за форму манифеста: значения по умолчанию, допустимые
 * имена, существование файлов и шаблонов. Ошибки уходят в PluginLog и видны
 * в админке, сам манифест всё равно возвращается — с пометкой `compatible`.
 */
final class ManifestNormalizer
{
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

    public function __construct(private readonly PluginLog $log)
    {
    }

    /**
     * Привести манифест к внутреннему виду и проверить секции.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function normalize(string $slug, string $dir, array $data): array
    {
        $incompatible = PluginManager::compatibilityError($data);
        if ($incompatible !== null) {
            $this->log->error($slug, $incompatible);
        }

        // Права, которые плагин объявляет для себя: их валидация capacity ниже
        // не должна отклонять как «не из config/capabilities.php», ведь плагин
        // вводит их сам (секция capabilities).
        $declared = CapabilityRegistry::declared()[$slug] ?? [];
        $routes = $this->normalizeRoutes($slug, $dir, $data['routes'] ?? null);

        return [
            'slug' => $slug,
            'name' => trim((string) ($data['name'] ?? $slug)) ?: $slug,
            'version' => trim((string) ($data['version'] ?? '')),
            'description' => trim((string) ($data['description'] ?? '')),
            'author' => trim((string) ($data['author'] ?? '')),
            'class' => trim((string) ($data['class'] ?? '')),
            'file' => trim((string) ($data['file'] ?? 'plugin.php')) ?: 'plugin.php',
            'api' => PluginManager::API_VERSION,
            'requires' => is_array($data['requires'] ?? null) ? $data['requires'] : [],
            'compatible' => $incompatible === null,
            'incompatible' => $incompatible,
            'capability' => $this->normalizeCapability($slug, $data['capability'] ?? null, $declared),
            'routes' => $routes,
            'assets' => $this->normalizeAssets($slug, $dir, $data['assets'] ?? null),
            'settings' => $this->normalizeSettings($slug, $dir, $data['settings'] ?? null),
            'admin_menu' => $this->normalizeAdminMenu($slug, $data['admin_menu'] ?? null, $declared, $routes),
            'dir' => $dir,
        ];
    }

    /**
     * Секция admin_menu: пункт меню админки или их список.
     *
     * Пункт — объект {label, url, icon}. URL обязан быть относительным:
     * плагин не должен утащить админа на чужой домен из внутреннего меню.
     *
     * @param list<string> $declared права, объявленные плагином
     * @param array<int, array{file:string,admin:bool,prefix:?string}> $routes маршруты плагина
     * @return array<int, array{label:string,url:string,icon:string,capability:string|null}>
     */
    private function normalizeAdminMenu(string $slug, mixed $raw, array $declared = [], array $routes = []): array
    {
        if ($raw === null || $raw === false || $raw === '') {
            return [];
        }

        $items = is_array($raw) && array_is_list($raw) ? $raw : [$raw];
        $menu = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                $this->log->error($slug, 'пункт admin_menu должен быть объектом {label, url}');

                continue;
            }

            $label = trim((string) ($item['label'] ?? ''));
            $url = trim((string) ($item['url'] ?? ''));
            $icon = trim((string) ($item['icon'] ?? ''));

            if ($label === '') {
                $this->log->error($slug, 'пункт admin_menu без label');

                continue;
            }

            // Только внутренние адреса: «//host» и «javascript:» отсекаются.
            if ($url === '' || !str_starts_with($url, '/') || str_starts_with($url, '//')) {
                $this->log->error($slug, sprintf('пункт admin_menu «%s»: url должен начинаться с «/»', $label));

                continue;
            }

            if ($icon !== '' && !preg_match('/^[a-z0-9-]+$/', $icon)) {
                $icon = '';
            }

            if (!$this->adminMenuUrlExists($url, $slug, $routes)) {
                $this->log->error($slug, sprintf('пункт admin_menu «%s»: адрес %s не найден среди маршрутов ядра и плагина', $label, $url));
            }

            $menu[] = [
                'label' => $label,
                'url' => $url,
                'icon' => $icon,
                // null — наследуем право плагина; своё право пункта проверяется так же.
                'capability' => isset($item['capability']) ? $this->normalizeCapability($slug, $item['capability'], $declared) : null,
            ];
        }

        return $menu;
    }

    /**
     * Секция routes: строка, объект {file, admin} или массив таких объектов.
     *
     * @return array<int, array{file:string,admin:bool,prefix:?string}>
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
                $this->log->error($slug, 'секция routes без имени файла');

                continue;
            }

            $path = $dir . '/' . ltrim($file, '/');
            if (!is_file($path)) {
                $this->log->error($slug, sprintf('файл маршрутов %s не найден', $file));

                continue;
            }

            $this->warnDuplicateRoutePrefix($slug, $path, $prefix);

            $routes[] = ['file' => $path, 'admin' => $admin, 'prefix' => $prefix];
        }

        return $routes;
    }

    /** Предупредить, если путь в routes.php уже начинается с префикса группы. */
    private function warnDuplicateRoutePrefix(string $slug, string $file, ?string $prefix): void
    {
        $source = @file_get_contents($file);
        if (!is_string($source)) {
            return;
        }

        if (preg_match_all("/Route::(?:get|post|put|patch|delete|options|any|match)\\(\\s*'([^']+)'/i", $source, $matches) === false) {
            return;
        }

        $effective = '/' . trim($prefix ?? '/plugin/' . $slug, '/');
        foreach ($matches[1] as $routePath) {
            $normalized = '/' . ltrim((string) $routePath, '/');
            if ($normalized === $effective || str_starts_with($normalized, $effective . '/')) {
                $this->log->error($slug, sprintf(
                    'путь маршрута %s уже начинается с префикса %s; укажите путь относительно префикса',
                    (string) $routePath,
                    $effective
                ));
            }
        }
    }

    /**
     * Существует ли адрес пункта admin_menu среди маршрутов ядра или плагина.
     *
     * @param array<int, array{file:string,admin:bool,prefix:?string}> $routes
     */
    private function adminMenuUrlExists(string $url, string $slug, array $routes): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: $url);
        $path = '/' . trim($path, '/');
        if ($path === '/') {
            return true;
        }

        $patterns = $this->coreRoutePatterns();
        foreach ($routes as $route) {
            foreach ($this->pluginRoutePatterns($slug, $route) as $pattern) {
                $patterns[] = $pattern;
            }
        }

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Шаблоны GET- и прочих маршрутов ядра из routes/map.php.
     *
     * @return list<string>
     */
    private function coreRoutePatterns(): array
    {
        static $patterns = null;
        if ($patterns !== null) {
            return $patterns;
        }

        $patterns = [];
        $source = @file_get_contents(dirname(__DIR__, 3) . '/routes/map.php');
        if (!is_string($source)) {
            return $patterns;
        }

        $prefix = '';
        foreach (preg_split('/\R/', $source) ?: [] as $line) {
            if (preg_match("/->prefix\\('([^']+)'\\)/", $line, $match) === 1 && !str_contains($match[1], '.')) {
                $prefix = rtrim($match[1], '/');
            }
            if (trim($line) === 'Route::endGroup();') {
                $prefix = '';
            }
            if (preg_match("/Route::(?:get|post|put|patch|delete|options|any|match)\\(\\s*'([^']+)'/i", $line, $match) !== 1) {
                continue;
            }

            $path = $prefix . $match[1];
            if ($path === '') {
                $path = '/';
            }
            if (!str_starts_with($path, '/')) {
                $path = '/' . $path;
            }
            // Корневой catch-all /{slug} подтвердил бы почти любой адрес.
            if (preg_match('#^/\{[^/]+\}$#', $path) === 1) {
                continue;
            }
            $patterns[] = $this->pathPatternToRegex($path);
        }

        return $patterns;
    }

    /**
     * @param array{file:string,admin:bool,prefix:?string} $route
     * @return list<string>
     */
    private function pluginRoutePatterns(string $slug, array $route): array
    {
        $file = (string) ($route['file'] ?? '');
        $source = is_file($file) ? @file_get_contents($file) : '';
        if (!is_string($source)) {
            return [];
        }

        $prefix = (string) ($route['prefix'] ?? '') ?: '/plugin/' . $slug;
        $prefix = '/' . trim($prefix, '/');
        $patterns = [];

        if (preg_match_all("/Route::(?:get|post|put|patch|delete|options|any|match)\\(\\s*'([^']+)'/i", $source, $matches) === false) {
            return [];
        }

        foreach ($matches[1] as $routePath) {
            $routePath = trim((string) $routePath);
            if ($prefix === '/' && ($routePath === '/' || $routePath === '')) {
                $full = '/';
            } elseif ($routePath === '/' || $routePath === '') {
                $full = $prefix;
            } else {
                $full = $prefix . '/' . ltrim($routePath, '/');
            }
            if (!str_starts_with($full, '/')) {
                $full = '/' . $full;
            }
            $patterns[] = $this->pathPatternToRegex($full);
        }

        return $patterns;
    }

    private function pathPatternToRegex(string $path): string
    {
        $path = '/' . trim($path, '/');
        if ($path === '/') {
            return '#^/$#';
        }

        $parts = preg_split('/(\{[^}]+\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$path];
        $regex = '';
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (str_starts_with($part, '{') && str_ends_with($part, '}')) {
                $regex .= '[^/]+';
            } else {
                $regex .= preg_quote($part, '#');
            }
        }

        return '#^' . $regex . '/?$#';
    }

    /**
     * Право, которое требуется для админ-страницы плагина и его пункта меню.
     *
     * По умолчанию `plugin.manage` — как у раздела «Плагины». Плагин, который
     * управляет настройками сайта, объявляет `settings.manage` и не открывается
     * редактору, у которого этого права нет.
     *
     * Право либо уже известно ядру (config/capabilities.php или узлы других
     * плагинов), либо объявлено самим плагином в `capabilities` — оба случая
     * принимаются. Всё остальное (опечатка) заменяется на `plugin.manage`.
     *
     * @param list<string> $declared права, объявленные плагином
     */
    private function normalizeCapability(string $slug, mixed $raw, array $declared = []): string
    {
        $default = 'plugin.manage';

        if (!is_string($raw) || trim($raw) === '') {
            return $default;
        }

        $capability = trim($raw);

        if (!preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $capability)) {
            $this->log->error($slug, sprintf('некорректное имя capability «%s», используется %s', $capability, $default));

            return $default;
        }

        $known = in_array($capability, Gate::known(), true);
        $own = in_array($capability, $declared, true);

        if (!$known && !$own) {
            $this->log->error($slug, sprintf('capability «%s» не объявлена в config/capabilities.php и не в списке capabilities плагина, используется %s', $capability, $default));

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
            $this->log->error($slug, sprintf('недопустимый префикс маршрутов «%s»', (string) $raw));

            return null;
        }

        $first = explode('/', trim($prefix, '/'))[0];

        if (in_array($first, self::RESERVED_PREFIXES, true)) {
            $this->log->error($slug, sprintf('префикс %s занят ядром', $prefix));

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
            $this->log->error($slug, sprintf('папка статики %s не найдена', $folder));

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
            $this->log->error($slug, sprintf('шаблон настроек %s не найден', $template));
            $template = null;
        }

        $fields = [];
        foreach ((array) ($raw['fields'] ?? []) as $name => $field) {
            $name = (string) $name;
            if ($name === '' || !preg_match('/^[a-z0-9_]+$/i', $name) || !is_array($field)) {
                $this->log->error($slug, sprintf('некорректное поле настроек «%s»', $name));

                continue;
            }

            $type = (string) ($field['type'] ?? 'string');
            if (!in_array($type, PluginManager::FIELD_TYPES, true)) {
                $this->log->error($slug, sprintf('поле «%s»: неизвестный тип %s', $name, $type));
                $type = 'string';
            }

            $options = [];
            if ($type === 'select') {
                foreach ((array) ($field['options'] ?? []) as $key => $label) {
                    $options[(string) $key] = (string) $label;
                }
                if ($options === []) {
                    $this->log->error($slug, sprintf('поле «%s»: для select нужны options', $name));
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
            $this->log->error($slug, 'секция settings пуста: нет ни шаблона, ни полей');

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
}
