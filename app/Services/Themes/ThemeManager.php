<?php

declare(strict_types=1);

namespace App\Services\Themes;

use App\Models\Settings;

/**
 * Управление темами: поиск установленных тем, выбор активной.
 *
 * Активная тема хранится в настройке `site.theme`, fallback — `default`.
 * Темы лежат в корневой папке `themes/` проекта.
 */
final class ThemeManager
{
    public const SETTING_KEY = 'site.theme';

    private string $themesPath;

    private static ?array $themesCache = null;

    public function __construct()
    {
        // Корень проекта (тремя уровнями выше app/Services/Themes/)
        $this->themesPath = dirname(__DIR__, 3) . '/themes';
    }

    /**
     * Все установленные темы с корректным `theme.json`.
     *
     * @return array<string, array{slug:string,name:string,version:string,author:string,description:string,templates:array,preview:?string}>
     */
    public function themes(): array
    {
        if (self::$themesCache !== null) {
            return self::$themesCache;
        }

        $themes = [];

        foreach (glob($this->themesPath . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $slug = basename($directory);
            $manifest = $directory . '/theme.json';

            if (!is_file($manifest)) {
                continue;
            }

            $data = json_decode((string) file_get_contents($manifest), true);
            if (!is_array($data)) {
                continue;
            }

            $themes[$slug] = [
                'slug' => $slug,
                'name' => trim((string) ($data['name'] ?? $slug)) ?: $slug,
                'version' => trim((string) ($data['version'] ?? '')),
                'author' => trim((string) ($data['author'] ?? '')),
                'description' => trim((string) ($data['description'] ?? '')),
                'preview' => $this->findPreview($directory, (string) ($data['preview'] ?? '')),
                'templates' => is_array($data['templates'] ?? null) ? $data['templates'] : [],
            ];
        }

        uasort($themes, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return self::$themesCache = $themes;
    }

    /** Картинка-превью темы: из манифеста или стандартные имена в папке. */
    private function findPreview(string $directory, string $declared): ?string
    {
        if ($declared !== '') {
            $path = realpath($directory . '/' . ltrim($declared, '/'));

            return $path !== false && is_file($path) && str_starts_with($path, (string) realpath($directory))
                ? $path
                : null;
        }

        foreach (['preview.svg', 'preview.png', 'preview.jpg', 'preview.webp', 'screenshot.png', 'screenshot.jpg'] as $name) {
            $path = $directory . '/' . $name;
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Путь к картинке-превью темы (или null). */
    public function previewPath(string $slug): ?string
    {
        return $this->themes()[$slug]['preview'] ?? null;
    }
    public function exists(string $slug): bool
    {
        return isset($this->themes()[$slug]);
    }

    public function active(): string
    {
        $configured = trim((string) Settings::get(self::SETTING_KEY, ''));

        return $this->exists($configured) ? $configured : 'default';
    }

    public function activate(string $slug): bool
    {
        if (!$this->exists($slug)) {
            return false;
        }

        Settings::set(self::SETTING_KEY, $slug);

        return true;
    }

    public function path(string $slug): string
    {
        return $this->themesPath . '/' . $slug;
    }
}