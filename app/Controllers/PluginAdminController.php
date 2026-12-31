<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\Translates;
use App\Services\Auth\AuthService;
use App\Services\Plugins\PluginSettings;
use App\Services\Plugins\PluginText;
use Hleb\Base\Controller;
use Hleb\Http403ForbiddenException;
use Hleb\Http404NotFoundException;
use App\Services\Security\Csrf;

/**
 * Настройки плагина в админке.
 *
 * Форма собирается автоматически из секции `settings.fields` манифеста,
 * но плагин может положить рядом свой шаблон `settings.twig` и получить
 * полный контроль над разметкой. Сохранение, CSRF и флеш-сообщения —
 * всегда на стороне ядра, чтобы плагину не приходилось писать контроллер.
 */final class PluginAdminController extends Controller
{
    use Translates;

    /** Страница настроек плагина. */
    public function show(string $slug): string
    {
        $manifest = $this->manifestOr404($slug);
        $this->requireCapability($manifest);
        $store = new PluginSettings(
            $slug,
            (array) ($manifest['settings']['fields'] ?? []),
            $this->container->typedSettings(),
        );

        $custom = (string) ($manifest['settings']['template'] ?? '');
        $template = 'admin/plugins/settings';

        if ($custom !== '') {
            $id = '@plugin-' . $slug . '/' . preg_replace('/\.twig$/i', '', $custom);
            if ($this->container->viewFinder()->twig()->getLoader()->exists($id . '.twig')) {
                $template = $id;
            }
        }

        $display = $manifest;
        $display['name'] = $this->pluginName($slug, $manifest);
        $display['description'] = PluginText::translate($slug, (string) ($manifest['description'] ?? ''));

        return $this->container->viewFinder()->render($template, [
            'title' => $this->t('admin.plugin_settings_title', ['name' => $display['name']]),
            'active' => 'plugins',
            'plugin' => $display,
            'slug' => $slug,
            'fields' => $store->fields(),
            'values' => $store->values(),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Сохранить настройки плагина (POST). */
    public function save(string $slug): void
    {
        $manifest = $this->manifestOr404($slug);
        $this->requireCapability($manifest);


        $store = new PluginSettings(
            $slug,
            (array) ($manifest['settings']['fields'] ?? []),
            $this->container->typedSettings(),
        );
        $displayName = $this->pluginName($slug, $manifest);

        if ($this->request()->post('action')->asString() === 'reset') {
            $store->reset();
            $this->container->appSession()->setFlash('admin', $this->t('admin.plugin_settings_reset', ['name' => $displayName]));
            $this->container->appRedirect()->to(route('admin.plugins.show', ['slug' => $slug]));
        }

        $input = [];
        foreach (array_keys($store->fields()) as $name) {
            $input[$name] = $this->request()->post($name)->asString();
        }

        $store->save($input);
        $this->container->appSession()->setFlash('admin', $this->t('admin.plugin_settings_saved', ['name' => $displayName]));
        $this->container->appRedirect()->to(route('admin.plugins.show', ['slug' => $slug]));
    }

    /**
     * Отображаемое имя плагина: перевод из манифеста (`plugin.{slug}.name`).
     *
     * @param array<string, mixed> $manifest
     */
    private function pluginName(string $slug, array $manifest): string
    {
        return PluginText::translate($slug, (string) ($manifest['name'] ?? ''));
    }

    /**
     * Право из манифеста: по умолчанию plugin.manage (как раздел «Плагины»).
     *
     * Страница плагина — общий раздел ядра, поэтому без проверки редактор
     * открыл бы настройки плагина, объявившего `settings.manage`.
     *
     * @param array<string, mixed> $manifest
     */
    private function requireCapability(array $manifest): void
    {
        $capability = (string) ($manifest['capability'] ?? 'plugin.manage');

        if (!($this->container->auth())->can($capability)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /**
     * Манифест плагина с настройками или 404.
     *
     * @return array<string, mixed>
     */
    private function manifestOr404(string $slug): array
    {
        $manifest = $this->container->plugins()->manifest($slug);

        if ($manifest === null || ($manifest['settings'] ?? null) === null) {
            throw new Http404NotFoundException();
        }

        return $manifest;
    }

}
