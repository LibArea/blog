<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Content\PluginTypes;
use App\Services\Content\PostTypes;
use App\Services\Plugins\PluginInstaller;
use App\Services\Plugins\PluginText;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: список плагинов, включение и выключение.
 */
final class PluginListController extends Controller
{
    use AdminHelpers;

    /**
     * Список плагинов с возможностью включения/выключения.
     */
    public function plugins(): string
    {
        $manager = $this->container->plugins();

        // Прочитать типы плагинов до вывода: иначе ошибки секции types
        // останутся только в логе.
        PostTypes::all();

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








    /**
     * Установить плагин из ZIP (POST).
     *
     * Архив должен содержать папку плагина с plugin.json внутри. Существующий
     * плагин не перезаписывается: сначала его нужно удалить вручную.
     */
    public function installPlugin(): void
    {

        $file = $this->request()->getFiles('plugin_zip');
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            Session::setFlash('admin_error', $this->t('admin.plugin_not_uploaded'));
            Redirect::to(route('admin.plugins.index'));

            return;
        }

        $name = (string) ($file['name'] ?? '');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
            Session::setFlash('admin_error', $this->t('admin.plugin_zip_bad'));
            Redirect::to(route('admin.plugins.index'));

            return;
        }

        $result = (new PluginInstaller(dirname(__DIR__, 3) . '/plugins'))->install((string) $file['tmp_name']);

        if ($result['status'] === 'error') {
            Session::setFlash('admin_error', $this->t((string) ($result['error'] ?? 'admin.plugin_zip_bad')));
            Redirect::to(route('admin.plugins.index'));
        }

        Session::setFlash('admin', $this->t('admin.plugin_installed', [
            'slug' => (string) ($result['slug'] ?? ''),
            'version' => (string) ($result['version'] ?? ''),
        ]));

        if (($result['signed'] ?? false) !== true) {
            Session::setFlash('admin_error', $this->t('admin.plugin_unsigned'));
        }

        Redirect::to(route('admin.plugins.index'));
    }

    /**
     * Удалить плагин с диска (POST).
     *
     * Удалять можно только выключенный плагин: пока он активен, его классы
     * и маршруты зарегистрированы в текущем запросе, и файлы исчезнут
     * из-под работающего кода. Настройки плагина (`plugin.{slug}.*`) тоже
     * удаляются, чтобы при повторной установке не всплыли старые значения.
     */
    public function deletePlugin(): void
    {

        $slug = trim((string) $this->request()->post('slug')->asString());
        $manager = $this->container->plugins();

        // Прочитать типы плагинов до вывода: иначе ошибки секции types
        // останутся только в логе.
        PostTypes::all();

        if ($slug === '' || !isset($manager->all()[$slug])) {
            Session::setFlash('admin_error', $this->t('admin.plugin_not_found'));
            Redirect::to(route('admin.plugins.index'));
        }

        if ($manager->isActive($slug)) {
            Session::setFlash('admin_error', $this->t('admin.plugin_delete_active'));
            Redirect::to(route('admin.plugins.index'));
        }

        $result = (new PluginInstaller(dirname(__DIR__, 3) . '/plugins'))->delete($slug);

        if ($result['status'] === 'error') {
            Session::setFlash('admin_error', $this->t((string) ($result['error'] ?? 'admin.plugin_delete_failed')));
            Redirect::to(route('admin.plugins.index'));
        }

        $this->container->typedSettings()->removePrefix('plugin.' . $slug . '.');

        Session::setFlash('admin', $this->t('admin.plugin_deleted', ['slug' => $slug]));
        Redirect::to(route('admin.plugins.index'));
    }

    /** Включить плагин (POST). */
    public function activatePlugin(): void
    {

        $slug = trim((string) $this->request()->post('slug')->asString());

        if ($slug !== '' && $this->container->plugins()->activate($slug)) {
            Session::setFlash('admin', $this->t('admin.plugin_enabled_msg', ['slug' => $slug]));
        } else {
            Session::setFlash('admin_error', $this->t('admin.plugin_activate_failed'));
        }

        Redirect::to(route('admin.plugins.index'));
    }








    /** Выключить плагин (POST). */
    public function deactivatePlugin(): void
    {

        $slug = trim((string) $this->request()->post('slug')->asString());

        if ($slug !== '') {
            $this->container->plugins()->deactivate($slug);
            Session::setFlash('admin', $this->t('admin.plugin_disabled_msg', ['slug' => $slug]));
        }

        Redirect::to(route('admin.plugins.index'));
    }
}
