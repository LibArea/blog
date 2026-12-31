<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Services\Plugins\CapabilityRegistry;
use App\Services\Plugins\PluginManager;
use App\Services\Security\Gate;

/**
 * Типы записей, объявленные плагинами.
 *
 * Плагин указывает в манифесте секцию `types` — имя файла относительно своей папки
 * или сам массив описаний:
 *
 *   "types": "types.php"
 *
 * Файл возвращает массив вида `['review' => [...]]`, где значение — те же ключи,
 * что и в `config/post_types.php`. Ядро не отличает такой тип от встроенного:
 * он попадает в `EntryTypes` и получает адрес, шаблон, поля и флаги выдачи.
 *
 * Правила проверки: имя типа в нижнем регистре, без дефисов; шаблон обязателен;
 * адрес типа не может повторять адрес уже объявленного типа; право — только из
 * `config/capabilities.php`. Ошибки пишутся в `storage/logs/plugins.log` и
 * показываются на странице плагинов.
 */
final class PluginTypes
{
    /** Имя типа: строчная латиница, цифры и подчёркивание, до 30 символов. */
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{1,29}$/';

    /** @var array<int, string> */
    private static array $errors = [];

    /**
     * Типы всех включённых плагинов.
     *
     * @param array<string, array<string, mixed>> $existing уже известные типы
     * @return array<string, array<string, mixed>>
     */
    public static function all(array $existing = []): array
    {
        self::$errors = [];

        return self::scan(
            dirname(__DIR__, 3) . '/plugins',
            $existing,
            self::enabledMap()
        );
    }

    /**
     * Прочитать типы из папки плагинов. Отдельный вход нужен тестам.
     *
     * @param array<string, array<string, mixed>> $existing уже известные типы
     * @param array<string, true>|null $enabled null — все найденные плагины
     * @return array<string, array<string, mixed>>
     */
    public static function scan(string $root, array $existing = [], ?array $enabled = null): array
    {
        $types = [];
        $routes = [];

        foreach ($existing as $key => $config) {
            $route = (string) ($config['route'] ?? '');
            if ($route !== '') {
                $routes[$route] = (string) $key;
            }
        }

        foreach (glob(rtrim($root, '/\\') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $slug = basename($dir);
            if ($enabled !== null && !isset($enabled[$slug])) {
                continue;
            }

            $manifest = self::manifest($dir);
            if ($manifest === null) {
                continue;
            }

            $raw = self::definitions($slug, $dir, $manifest['types'] ?? null);
            if ($raw === null) {
                continue;
            }

            foreach ($raw as $key => $config) {
                $key = (string) $key;

                if (!is_array($config)) {
                    self::error($slug, sprintf('описание типа «%s» должно быть массивом', $key));

                    continue;
                }

                if (!preg_match(self::KEY_PATTERN, $key)) {
                    self::error($slug, sprintf('некорректное имя типа «%s»', $key));

                    continue;
                }

                if (isset($existing[$key]) || isset($types[$key])) {
                    self::error($slug, sprintf('тип «%s» уже объявлен', $key));

                    continue;
                }

                $config = self::validate($slug, $key, $config, $routes, CapabilityRegistry::declared($root));
                if ($config === null) {
                    continue;
                }

                $route = (string) ($config['route'] ?? '');
                if ($route !== '') {
                    $routes[$route] = $key;
                }

                $types[$key] = EntryTypes::normalizeType($key, $config);
            }
        }

        return $types;
    }

    /** @return array<int, string> */
    public static function errors(): array
    {
        return self::$errors;
    }

    /** @return array<string, mixed>|null */
    private static function manifest(string $dir): ?array
    {
        $file = $dir . '/plugin.json';
        if (!is_file($file)) {
            return null;
        }

        $raw = (string) file_get_contents($file);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /**
     * Описания типов из секции `types`: имя файла или массив.
     *
     * @return array<string, mixed>|null
     */
    private static function definitions(string $slug, string $dir, mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_string($raw)) {
            $path = realpath($dir . '/' . ltrim($raw, '/\\'));
            $base = realpath($dir);

            if ($path === false || $base === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
                self::error($slug, sprintf('файл типов «%s» не найден в папке плагина', $raw));

                return null;
            }

            try {
                $data = require $path;
            } catch (\Throwable $e) {
                self::error($slug, 'файл типов не загружен: ' . $e->getMessage());

                return null;
            }
        } else {
            $data = $raw;
        }

        if (!is_array($data)) {
            self::error($slug, 'секция types должна быть файлом или массивом описаний');

            return null;
        }

        return $data;
    }

    /**
     * Проверить описание типа. null — тип отклонён.
     *
     * @param array<string, mixed> $config
     * @param array<string, string> $routes адрес => имя типа
     * @param array<string, list<string>> $declaredMap slug => права плагина
     * @return array<string, mixed>|null
     */
    private static function validate(string $slug, string $key, array $config, array $routes, array $declaredMap = []): ?array
    {
        $declared = is_array($declaredMap[$slug] ?? null) ? $declaredMap[$slug] : [];
        $label = trim((string) ($config['label'] ?? ''));
        if ($label === '') {
            self::error($slug, sprintf('у типа «%s» нет label', $key));

            return null;
        }

        $template = trim((string) ($config['template'] ?? ''));
        if ($template === '') {
            self::error($slug, sprintf('у типа «%s» нет шаблона', $key));

            return null;
        }

        $route = $config['route'] ?? null;
        if ($route !== null && $route !== '') {
            if (!is_string($route) || !str_starts_with($route, '/')) {
                self::error($slug, sprintf('адрес типа «%s» должен начинаться с «/»', $key));

                return null;
            }

            if (!str_contains($route, '{slug}')) {
                self::error($slug, sprintf('адрес типа «%s» должен содержать {slug}', $key));

                return null;
            }

            if (isset($routes[$route])) {
                self::error($slug, sprintf('адрес «%s» типа «%s» уже занят типом «%s»', $route, $key, $routes[$route]));

                return null;
            }
        }

        $listRoute = $config['list_route'] ?? null;
        if ($listRoute !== null && $listRoute !== '' && (!is_string($listRoute) || !str_starts_with($listRoute, '/'))) {
            self::error($slug, sprintf('адрес списка типа «%s» должен начинаться с «/»', $key));

            return null;
        }

        $adminUrl = $config['admin_url'] ?? null;
        if ($adminUrl !== null && $adminUrl !== '' && (!is_string($adminUrl) || !str_starts_with($adminUrl, '/admin'))) {
            self::error($slug, sprintf('раздел админки типа «%s» должен начинаться с «/admin»', $key));

            return null;
        }

        if (isset($config['fields']) && !is_array($config['fields'])) {
            self::error($slug, sprintf('поля типа «%s» должны быть массивом', $key));

            return null;
        }

        $rawCap = $config['capability'] ?? null;
        $capability = is_string($rawCap) ? trim($rawCap) : '';
        if ($capability !== '') {
            if (!in_array($capability, Gate::known(), true) && !in_array($capability, $declared, true)) {
                self::error($slug, sprintf('право «%s» типа «%s» не объявлено в config/capabilities.php и не в списке capabilities плагина', $capability, $key));
                $config['capability'] = 'content.edit';
            }
        } elseif ($rawCap !== null && $rawCap !== '') {
            // capability есть, но это не непустая строка — сбросить на дефолт.
            self::error($slug, sprintf('право типа «%s» должно быть строкой', $key));
            $config['capability'] = 'content.edit';
        }

        return $config;
    }

    /**
     * Включённые плагины: slug => true. Пустой список — ни один плагин не активен.
     *
     * @return array<string, true>
     */
    private static function enabledMap(): array
    {
        try {
            $manager = \App\Bootstrap\ContainerFactory::getSingleton(PluginManager::class);
            $slugs = $manager instanceof PluginManager ? $manager->enabled() : [];
        } catch (\Throwable) {
            return [];
        }

        $map = [];
        foreach ($slugs as $item) {
            if ($item !== '') {
                $map[$item] = true;
            }
        }

        return $map;
    }

    private static function error(string $slug, string $message): void
    {
        self::$errors[] = sprintf('%s: %s', $slug, $message);

        $dir = dirname(__DIR__, 3) . '/storage/logs';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return;
        }

        @file_put_contents(
            $dir . '/plugins.log',
            sprintf("[%s] %s: %s\n", date('Y-m-d H:i:s'), $slug, $message),
            FILE_APPEND | LOCK_EX
        );
    }
}
