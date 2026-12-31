<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Bootstrap\ContainerInterface;
use App\Services\Hooks\HookManager;
use App\Services\I18n\TranslatorService;

/**
 * Загрузка классов активных плагинов и их автозагрузка.
 */
final class PluginLoader
{
    public function __construct(
        private readonly HookManager $hooks,
        private readonly PluginLog $log,
    ) {
    }

    /** @param array<string, mixed> $manifest */
    public function load(array $manifest, ?ContainerInterface $container = null): void
    {
        // Несовместимый плагин виден в списке с ошибкой, но не исполняется.
        if (($manifest['compatible'] ?? true) === false) {
            return;
        }

        $file = $manifest['dir'] . '/' . $manifest['file'];

        if (!is_file($file)) {
            $this->log->error($manifest['slug'], TranslatorService::instance()->t('admin.plugin_err_file', ['slug' => $manifest['slug'], 'file' => $manifest['file']]));

            return;
        }

        if (str_starts_with((string) file_get_contents($file, false, null, 0, 3), "\xEF\xBB\xBF")) {
            $this->log->error($manifest['slug'], 'файл ' . $manifest['file'] . ' начинается с BOM — удалите BOM, иначе PHP не выполнит его');

            return;
        }

        // Автозагрузка классов плагина: пространство имён из манифеста
        // (Plugins\AiAssistant\Plugin) закрепляется за его папкой.
        $this->registerAutoload($manifest['class'], $manifest['dir']);

        try {
            require_once $file;

            $class = $manifest['class'];
            if ($class === '' || !class_exists($class)) {
                $this->log->error($manifest['slug'], TranslatorService::instance()->t('admin.plugin_err_class', ['slug' => $manifest['slug']]));

                return;
            }

            if (!is_subclass_of($class, AbstractPlugin::class)) {
                $this->log->error($manifest['slug'], TranslatorService::instance()->t('admin.plugin_err_abstract', ['slug' => $manifest['slug']]));

                return;
            }

            /** @var AbstractPlugin $plugin */
            $plugin = new $class($this->hooks, $container);
            $plugin->setMeta($manifest);
            $plugin->register();
        } catch (\Throwable $e) {
            $this->log->error($manifest['slug'], $e->getMessage());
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
}
