<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Admin\PluginAdminService;
use App\Services\Content\PluginTypes;
use App\Services\Plugins\PluginText;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;

/**
 * Админка: список плагинов, включение и выключение.
 */
final class PluginListController extends Controller
{
    use AdminHelpers;

    /** Список плагинов с возможностью включения/выключения. */
    public function plugins(): string
    {
        $manager = $this->container->plugins();

        // Прочитать типы плагинов до вывода: иначе ошибки секции types
        // останутся только в логе.
        $this->container->entryTypes()->all();

        $plugins = [];
        foreach ($manager->all() as $slug => $manifest) {
            $manifest['name'] = PluginText::translate((string) $slug, (string) ($manifest['name'] ?? ''));
            $manifest['description'] = PluginText::translate((string) $slug, (string) ($manifest['description'] ?? ''));
            $plugins[$slug] = $manifest;
        }

        return $this->adminRender('admin/plugins/index', [
            'title' => $this->t('admin.plugins_title'),
            'active' => 'plugins',
            'plugins' => $plugins,
            'enabled' => $manager->enabled(),
            'errors' => array_merge($manager->errors(), PluginTypes::errors()),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Установить плагин из ZIP (POST). */
    public function installPlugin(): void
    {
        $file = $this->request()->getFiles('plugin_zip');
        $result = $this->service()->install(is_array($file) ? $file : []);

        $this->container->appSession()->setFlash($result['ok'] ? 'admin' : 'admin_error', $result['message']);
        if ($result['ok'] && isset($result['warning'])) {
            $this->container->appSession()->setFlash('admin_error', $result['warning']);
        }
        $this->container->appRedirect()->to(route('admin.plugins.index'));
    }

    /** Удалить плагин с диска (POST). */
    public function deletePlugin(): void
    {
        $slug = trim((string) $this->request()->post('slug')->asString());
        $this->flashAndRedirect($this->service()->delete($slug));
    }

    /** Включить плагин (POST). */
    public function activatePlugin(): void
    {
        $slug = trim((string) $this->request()->post('slug')->asString());
        $this->flashAndRedirect($this->service()->activate($slug));
    }

    /** Выключить плагин (POST). */
    public function deactivatePlugin(): void
    {
        $slug = trim((string) $this->request()->post('slug')->asString());
        $this->flashAndRedirect($this->service()->deactivate($slug));
    }

    /** @param array{ok: bool, message: string} $result */
    private function flashAndRedirect(array $result): void
    {
        if ($result['message'] !== '') {
            $this->container->appSession()->setFlash($result['ok'] ? 'admin' : 'admin_error', $result['message']);
        }
        $this->container->appRedirect()->to(route('admin.plugins.index'));
    }

    private function service(): PluginAdminService
    {
        return new PluginAdminService(
            $this->container->plugins(),
            $this->container->typedSettings(),
            new \App\Services\Plugins\PluginInstaller(
                dirname(__DIR__, 3) . '/plugins',
                $this->container->typedSettings(),
                $this->container->auditService(),
            ),
        );
    }
}
