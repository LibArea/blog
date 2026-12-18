<?php

declare(strict_types=1);

namespace App\Services\Plugins;

/**
 * Права, объявленные плагинами.
 *
 * Плагин может ввести собственные capabilities (например, `review.manage`)
 * и выдать их своим ролям в админке — для этого в `plugin.json` есть секция:
 *
 *   "capabilities": ["review.manage"]
 *
 * Ядро собирает такие права сырым чтением манифестов и добавляет их к общему
 * списку известных прав (Gate::known()). Благодаря этому:
 *   - плагинная capability проходит валидацию manifest/типов (не отклоняется
 *     как «не объявлена в config/capabilities.php»);
 *   - она появляется в админке «Пользователи → роли» как отдельная галка;
 *   - администратор может выдать её роли, и Gate::allows() начнёт её учитывать.
 *
 * Важно: это прямое чтение plugin.json, а не через PluginManager. Иначе при
 * разборе манифеста (`ManifestNormalizer::normalizeCapability` зовёт
 * `Gate::known()`, а тот, в свою очередь, собирал бы права плагинов через
 * PluginManager) получилась бы бесконечная рекурсия. Здесь сканим файлы
 * независимо: чтение лёгкое, не трогает БД и не требует активных плагинов.
 *
 * Право из секции `capabilities` считается «новым» и добавляется в known.
 * Права же из `capability`/`admin_menu[].capability` — это ссылки на уже
 * существующие права (или на объявленные в `capabilities`): их не нужно
 * вносить в список, поэтому здесь мы их не собираем.
 */
final class CapabilityRegistry
{
    /** @var array<string, array<string, list<string>>>|null root => (slug => declared capabilities) */
    private static ?array $declared = null;

    /** @var array<string, array<string, true>|null>|null */
    private static ?array $merged = null;

    /** Паттерн имени capability: как в ManifestNormalizer. */
    public const CAPABILITY_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';

    /** Корень папки плагинов сайта по умолчанию. */
    public static function defaultRoot(): string
    {
        return dirname(__DIR__, 3) . '/plugins';
    }

    /**
     * Права, объявленные всеми найденными на диске плагинами.
     *
     * @return array<string, list<string>> slug => list of capabilities
     */
    public static function declared(?string $root = null): array
    {
        $root = $root ?? self::defaultRoot();
        $key = rtrim(str_replace('\\', '/', $root), '/');

        if (isset(self::$declared[$key])) {
            return self::$declared[$key];
        }

        $result = [];

        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $slug = basename($dir);
            $file = $dir . '/plugin.json';

            if (!is_file($file)) {
                continue;
            }

            $raw = (string) file_get_contents($file);
            if (str_starts_with($raw, "\xEF\xBB\xBF")) {
                $raw = substr($raw, 3);
            }

            $data = json_decode($raw, true);
            if (!is_array($data)) {
                continue;
            }

            $caps = [];
            foreach ((array) ($data['capabilities'] ?? []) as $cap) {
                if (is_string($cap) && preg_match(self::CAPABILITY_PATTERN, $cap)) {
                    $caps[] = $cap;
                }
            }

            $result[$slug] = array_values(array_unique($caps));
        }

        return self::$declared[$key] = $result;
    }

    /**
     * Единый набор всех «новых» прав плагинов (плоский список).
     *
     * @return list<string>
     */
    public static function pluginCapabilities(?string $root = null): array
    {
        $merged = [];

        foreach (self::declared($root) as $caps) {
            foreach ($caps as $cap) {
                $merged[$cap] = true;
            }
        }

        return array_keys($merged);
    }

    /**
     * Подмешать права плагинов к известным правам ядра (config/capabilities.php).
     *
     * @param list<string> $coreCaps права из конфига (Gate::capabilities())
     * @return list<string> объединённый список без дубликатов
     */
    public static function mergeWithCore(array $coreCaps, ?string $root = null): array
    {
        $merged = [];
        foreach ($coreCaps as $cap) {
            $merged[(string) $cap] = true;
        }
        foreach (self::pluginCapabilities($root) as $cap) {
            $merged[$cap] = true;
        }

        return array_keys($merged);
    }

    /** Сбросить кэш (прочее: после установки/удаления плагина из ZIP). */
    public static function forget(?string $root = null): void
    {
        if ($root === null) {
            self::$declared = null;
            self::$merged = null;

            return;
        }

        $key = rtrim(str_replace('\\', '/', $root), '/');
        unset(self::$declared[$key], self::$merged[$key]);
    }
}
