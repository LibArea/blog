<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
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

        return $this->adminRender('admin/plugins/index', [
            'title' => $this->t('admin.plugins_title'),
            'active' => 'plugins',
            'plugins' => $manager->all(),
            'enabled' => $manager->enabled(),
            'errors' => $manager->errors(),
            'csrf' => Csrf::token(),
        ]);
    }








    /** Включить плагин (POST). */
    public function activatePlugin(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/plugins');
        }

        $slug = trim((string) $this->request()->post('slug')->asString());

        if ($slug !== '' && $this->container->plugins()->activate($slug)) {
            Session::setFlash('admin', $this->t('admin.plugin_enabled_msg', ['slug' => $slug]));
        } else {
            Session::setFlash('admin_error', $this->t('admin.plugin_activate_failed'));
        }

        Redirect::to('/admin/plugins');
    }








    /** Выключить плагин (POST). */
    public function deactivatePlugin(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/plugins');
        }

        $slug = trim((string) $this->request()->post('slug')->asString());

        if ($slug !== '') {
            $this->container->plugins()->deactivate($slug);
            Session::setFlash('admin', $this->t('admin.plugin_disabled_msg', ['slug' => $slug]));
        }

        Redirect::to('/admin/plugins');
    }
}
