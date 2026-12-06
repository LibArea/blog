<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Models\Settings;
use App\Services\Hooks\HookManager;
use App\Services\I18n\TranslatorService;

/**
 * Менеджер плагинов.
 *
 * Плагины лежат в корневой папке `plugins/{slug}/`. Каждый содержит манифест
 * `plugin.json`:
 *
 *   {
 *     "name": "Название",
 *     "version": "1.0.0",
 *     "description": "Описание",
 *     "author": "Автор",
 *     "class": "Plugins\\Slug\\Plugin",   // FQCN класса плагина
 *     "file": "plugin.php"                // файл с классом (по умолчанию plugin.php)
 *   }
 *
 * Список включённых плагинов хранится в настройке `plugins.enabled`
 * (JSON-массив slug-ов). По умолчанию включены все найденные плагины,
 * пока пользователь не изменит набор.
 */
final class PluginManager
{
    public const SETTING_KEY = 'plugins.enabled';

    private readonly string $pluginsPath;

    private bool $booted = false;

    /** @var array<string, array> Кэш манифестов: slug => manifest. */
    private static ?array $discovered = null;

    /** @var array<int, string> Ошибки загрузки плагинов. */
    private array $errors = [];

    public function __construct(private readonly HookManager $hooks)
    {
        $this->pluginsPath = dirname(__DIR__, 3) . '/plugins';
    }

    /**
     * Все найденные плагины (slug => манифест).
     *
     * @return array<string, array{slug:string,name:string,version:string,description:string,author:string,class:string,file:string,dir:string}>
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

            $data = json_decode((string) file_get_contents($manifestFile), true);
            if (!is_array($data)) {
                continue;
            }

            $plugins[$slug] = [
                'slug' => $slug,
                'name' => trim((string) ($data['name'] ?? $slug)) ?: $slug,
                'version' => trim((string) ($data['version'] ?? '')),
                'description' => trim((string) ($data['description'] ?? '')),
                'author' => trim((string) ($data['author'] ?? '')),
                'class' => trim((string) ($data['class'] ?? '')),
                'file' => trim((string) ($data['file'] ?? 'plugin.php')) ?: 'plugin.php',
                'dir' => $dir,
            ];
        }

        uasort($plugins, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return self::$discovered = $plugins;
    }

    /** Список включённых slug-ов. */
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

    /** Включить плагин. */
    public function activate(string $slug): bool
    {
        if (!isset($this->all()[$slug])) {
            return false;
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

    /** Ошибки загрузки (для отладки/админки). */
    public function errors(): array
    {
        return $this->errors;
    }

    private function load(array $manifest): void
    {
        $file = $manifest['dir'] . '/' . $manifest['file'];

        if (!is_file($file)) {
            $this->errors[] = TranslatorService::instance()->t('admin.plugin_err_file', ['slug' => $manifest['slug'], 'file' => $manifest['file']]);
            return;
        }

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
            $this->errors[] = TranslatorService::instance()->t('admin.plugin_err_generic', ['slug' => $manifest['slug'], 'error' => $e->getMessage()]);
        }
    }

    private function saveEnabled(array $slugs): void
    {
        Settings::set(self::SETTING_KEY, json_encode(array_values(array_unique($slugs)), JSON_UNESCAPED_UNICODE));
    }
}