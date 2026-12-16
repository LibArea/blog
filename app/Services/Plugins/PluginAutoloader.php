<?php

declare(strict_types=1);

namespace App\Services\Plugins;

/**
 * Ранняя PSR-4-автозагрузка классов плагинов (`Plugins\Foo\Bar`).
 *
 * Маршруты плагинов разбираются до boot() менеджера плагинов, поэтому классы
 * контроллеров из routes.php должны загружаться ещё в точке входа. Модуль
 * намеренно не зависит от остального приложения и подключается через require_once
 * до инициализации фреймворка.
 */
final class PluginAutoloader
{
    private static bool $registered = false;

    public static function register(string $root): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        $pluginsDir = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'plugins';
        $map = [];

        foreach (glob($pluginsDir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $manifestFile = $dir . DIRECTORY_SEPARATOR . 'plugin.json';
            if (!is_file($manifestFile)) {
                continue;
            }

            $raw = (string) file_get_contents($manifestFile);
            if (str_starts_with($raw, "\xEF\xBB\xBF")) {
                $raw = substr($raw, 3);
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                continue;
            }

            $class = trim((string) ($data['class'] ?? ''));
            $pos = strrpos($class, '\\');
            if ($class === '' || $pos === false) {
                continue;
            }

            $prefix = substr($class, 0, $pos + 1);
            $map[$prefix] = $dir;
        }

        if ($map === []) {
            return;
        }

        // Длинные префиксы проверяем первыми (вложенные пространства имён).
        uksort($map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        spl_autoload_register(static function (string $name) use ($map): void {
            foreach ($map as $prefix => $dir) {
                if (!str_starts_with($name, $prefix)) {
                    continue;
                }

                $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($name, strlen($prefix)));
                $path = $dir . DIRECTORY_SEPARATOR . $relative . '.php';
                if (is_file($path)) {
                    require_once $path;
                }

                return;
            }
        });
    }
}
