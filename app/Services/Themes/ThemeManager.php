<?php

declare(strict_types=1);

namespace App\Services\Themes;

use App\Services\Settings\TypedSettings;

/**
 * Управление темами: поиск установленных тем, проверка манифеста, выбор активной.
 *
 * Активная тема хранится в настройке `site.theme`, fallback — `default`.
 * Тема может указать `parent` — тогда её шаблоны и статика наследуются от родителя.
 * Темы лежат в корневой папке `themes/` проекта.
 */
final class ThemeManager
{
    public const SETTING_KEY = 'site.theme';

    /** Базовая тема: она же источник админки, входа и страниц ошибок. */
    public const BASE = 'default';

    /** Разрешённые дизайн-токены манифеста. */
    private const TOKEN_KEYS = ['accent', 'bg', 'text', 'muted', 'border', 'radius', 'font', 'width'];

    /**
     * Что тема умеет настраивать. Ключ — возможность, значение — включена ли она
     * по умолчанию, если манифест молчит.
     *
     * @var array<string, bool>
     */
    private const SUPPORT_DEFAULTS = [
        'accent' => true,
        'font' => true,
        'width' => true,
        'header' => true,
        'masthead' => true,
        'greeting' => true,
        'cover' => true,
        'progress' => true,
        'sidebar' => false,
    ];
    private string $themesPath;

    /** @var array<string, array<string, mixed>>|null */
    /** @var array<string, array{slug:string,name:string,version:string,author:string,description:string,templates:array<int,string>,preview:?string,parent:?string,tokens:array<string,string>,supports:array<string,bool>,errors:array<int,string>,warnings:array<int,string>}>|null */
    private static ?array $themesCache = null;

    public function __construct(
        private readonly TypedSettings $settings,
    ) {
        $this->themesPath = dirname(__DIR__, 3) . '/themes';
    }

    /**
     * Все установленные темы с проверенным манифестом.
     *
     * @return array<string, array{slug:string,name:string,version:string,author:string,description:string,templates:array<int,string>,preview:?string,parent:?string,tokens:array<string,string>,supports:array<string,bool>,errors:array<int,string>,warnings:array<int,string>}>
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
            $data = is_array($data) ? $data : [];

            $errors = [];
            $warnings = [];

            $name = trim((string) ($data['name'] ?? ''));
            if ($name === '') {
                $errors[] = 'name';
                $name = $slug;
            }

            $version = trim((string) ($data['version'] ?? ''));
            if ($version === '') {
                $warnings[] = 'version';
            } elseif (!preg_match('/^\d+\.\d+(\.\d+)?$/u', $version)) {
                $errors[] = 'version';
            }

            $author = trim((string) ($data['author'] ?? ''));
            if ($author === '') {
                $warnings[] = 'author';
            }

            $parent = trim((string) ($data['parent'] ?? ''));
            if ($parent !== '') {
                if ($parent === $slug || $parent === self::BASE && $slug === self::BASE) {
                    $errors[] = 'parent';
                    $parent = '';
                } elseif (!is_dir($this->themesPath . '/' . $parent)) {
                    $errors[] = 'parent';
                    $parent = '';
                }
            }

            $templates = is_array($data['templates'] ?? null) ? $data['templates'] : [];
            $templates = array_values(array_map(static function ($template): string {
                return (string) $template;
            }, $templates));

            /** @var array{slug:string,name:string,version:string,author:string,description:string,templates:array<int,string>,preview:?string,parent:?string,tokens:array<string,string>,supports:array<string,bool>,errors:array<int,string>,warnings:array<int,string>} $entry */
            $entry = [
                'slug' => $slug,
                'name' => $name,
                'version' => $version,
                'author' => $author,
                'description' => trim((string) ($data['description'] ?? '')),
                'preview' => $this->findPreview($directory, (string) ($data['preview'] ?? '')),
                'templates' => $templates,
                'parent' => $parent !== '' ? $parent : null,
                'tokens' => $this->parseTokens($data['tokens'] ?? null),
                'supports' => $this->parseSupports($data['supports'] ?? null),
                'errors' => $errors,
                'warnings' => $warnings,
            ];

            $themes[$slug] = $entry;
        }

        // Родитель должен существовать и не образовывать цикл.
        foreach (array_keys($themes) as $slug) {
            $seen = [$slug => true];
            $parent = $themes[$slug]['parent'];

            while ($parent !== null) {
                if (isset($seen[$parent])) {
                    $themes[$slug]['errors'][] = 'parent_loop';
                    $themes[$slug]['parent'] = null;
                    break;
                }

                $seen[$parent] = true;
                $parent = isset($themes[$parent]) && $themes[$parent]['errors'] === []
                    ? $themes[$parent]['parent']
                    : null;
            }
        }

        uasort($themes, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return self::$themesCache = $themes;
    }

    /** Сбросить кэш манифестов (после установки, удаления или в тестах). */
    public static function flushCache(): void
    {
        self::$themesCache = null;
    }

    /** Путь к картинке-превью темы (или null). */
    public function previewPath(string $slug): ?string
    {
        return $this->themes()[$slug]['preview'] ?? null;
    }

    /** Тема установлена и её манифест корректен. */
    public function exists(string $slug): bool
    {
        $theme = $this->themes()[$slug] ?? null;

        return $theme !== null && $theme['errors'] === [];
    }

    /**
     * Цепочка наследования: тема → родитель → … → базовая.
     *
     * @return array<int, string>
     */
    public function chain(string $slug): array
    {
        $chain = [];
        $current = $slug;

        while ($current !== null && !in_array($current, $chain, true) && is_dir($this->path($current))) {
            $chain[] = $current;
            $theme = $this->themes()[$current] ?? null;
            $current = $theme['parent'] ?? null;
        }

        if (!in_array(self::BASE, $chain, true) && is_dir($this->path(self::BASE))) {
            $chain[] = self::BASE;
        }

        return $chain;
    }

    public function active(): string
    {
        $configured = trim((string) $this->settings->get(self::SETTING_KEY, ''));

        return $this->exists($configured) ? $configured : self::BASE;
    }

    public function activate(string $slug): bool
    {
        if (!$this->exists($slug)) {
            return false;
        }

        $this->settings->set(self::SETTING_KEY, $slug);

        return true;
    }

    public function path(string $slug): string
    {
        return $this->themesPath . '/' . $slug;
    }

    public function themesPath(): string
    {
        return $this->themesPath;
    }

    /** Кто использует тему как родителя.
     * @return array<int, array<string, mixed>> */
    public function childrenOf(string $slug): array
    {
        return array_values(array_filter(
            $this->themes(),
            static fn (array $theme): bool => ($theme['parent'] ?? null) === $slug
        ));
    }

    /**
     * Возможности темы: какие настройки оформления ей небезразличны.
     *
     * @return array<string, bool>
     */
    public function supportsMap(string $slug): array
    {
        $map = $this->themes()[$slug]['supports'] ?? [];

        return array_replace(self::SUPPORT_DEFAULTS, $map);
    }

    /** Поддерживает ли тема настройку оформления. */
    public function supports(string $slug, string $feature): bool
    {
        return $this->supportsMap($slug)[$feature] ?? false;
    }
    /** Токены дизайна активной темы с наследованием от родителей.
     * @return array<string, string> */
    public function tokens(string $slug): array
    {
        $tokens = [];

        foreach (array_reverse($this->chain($slug)) as $item) {
            $theme = $this->themes()[$item] ?? null;
            if ($theme !== null && $theme['tokens'] !== []) {
                $tokens = array_merge($tokens, $theme['tokens']);
            }
        }

        return $tokens;
    }

    /** Картинка-превью темы: из манифеста или стандартные имена. */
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

    /**
     * Дизайн-токены манифеста: только известные ключи и безопасные значения.
     *
     * @return array<string, string>
     */
    /** @return array<string, string> */
    private function parseTokens(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $tokens = [];
        foreach (self::TOKEN_KEYS as $key) {
            $value = $raw[$key] ?? null;
            if (!is_string($value)) {
                continue;
            }

            $value = trim($value);
            if ($value !== '' && $this->isSafeTokenValue($key, $value)) {
                $tokens[$key] = $value;
            }
        }

        return $tokens;
    }

    /**
     * Возможности темы из манифеста: только известные ключи и булевы значения.
     *
     * @return array<string, bool>
     */
    private function parseSupports(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $supports = [];

        foreach (array_keys(self::SUPPORT_DEFAULTS) as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }

            $value = $raw[$key];
            $supports[$key] = is_bool($value) ? $value : (bool) filter_var($value, FILTER_VALIDATE_BOOL);
        }

        return $supports;
    }
    /** Значение токена не должно ломать CSS. */
    private function isSafeTokenValue(string $key, string $value): bool
    {
        if (preg_match('/[;{}<>]/', $value)) {
            return false;
        }

        return match ($key) {
            'accent', 'bg', 'text', 'muted', 'border' => (bool) preg_match('/^(#[0-9a-fA-F]{3,8}|(rgb|rgba|hsl|hsla)\([0-9.,%\s]+\))$/', $value),
            'radius', 'width' => (bool) preg_match('/^\d+(\.\d+)?(px|rem|em|%)$/', $value),
            'font' => (bool) preg_match('/^[A-Za-z0-9 ,\'"\-]{1,120}$/', $value),
            default => false,
        };
    }
}
