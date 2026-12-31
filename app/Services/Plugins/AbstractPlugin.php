<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Bootstrap\ContainerInterface;
use App\Services\Hooks\HookManager;

/**
 * Базовый класс плагина.
 *
 * Плагин описывается манифестом `plugin.json` в своей папке (`plugins/{slug}/`),
 * а его класс наследуется от этого класса и регистрирует хуки в методе register().
 *
 * Пример:
 *   final class MyPlugin extends AbstractPlugin
 *   {
 *       public function register(): void
 *       {
 *           $this->addFilter('entry.content', fn (string $html, array $post) => $html . '<p>+</p>');
 *           $this->addAction('footer.end', fn () => print '<div>Привет</div>');
 *       }
 *   }
 */
abstract class AbstractPlugin
{
    protected HookManager $hooks;

    public function __construct(
        HookManager $hooks,
        protected readonly ?ContainerInterface $pluginContainer = null,
    ) {
        $this->hooks = $hooks;
    }

    /** Сервисы приложения, переданные загрузчиком плагинов. */
    protected function services(): ContainerInterface
    {
        if ($this->pluginContainer === null) {
            throw new \RuntimeException('Plugin services are not available');
        }

        return $this->pluginContainer;
    }

    /** Регистрация хуков плагина. Вызывается при загрузке активных плагинов. */
    abstract public function register(): void;

    /** Сокращение: зарегистрировать действие. */
    protected function addAction(string $hook, callable $callback, int $priority = 10): void
    {
        $this->hooks->addAction($hook, $callback, $priority);
    }

    /** Сокращение: зарегистрировать фильтр. */
    protected function addFilter(string $hook, callable $callback, int $priority = 10): void
    {
        $this->hooks->addFilter($hook, $callback, $priority);
    }

    /**
     * Метаданные плагина (передаются менеджером при загрузке).
     *
     * @var array<string, mixed>
     */
    protected array $meta = [];

    /** @param array<string, mixed> $meta */
    public function setMeta(array $meta): void
    {
        $this->meta = $meta;
    }

    /**
     * Метаданные из манифеста (slug, name, version, dir и т.д.).
     *
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return $this->meta;
    }

    /** Slug плагина из манифеста. */
    public function slug(): string
    {
        return (string) ($this->meta['slug'] ?? '');
    }

    /** Настройки плагина из манифеста. */
    protected function settings(): PluginSettings
    {
        $services = $this->services();
        $manifest = $services->plugins()->manifest($this->slug());

        return new PluginSettings(
            $this->slug(),
            (array) ($manifest['settings']['fields'] ?? []),
            $services->typedSettings(),
        );
    }
}
