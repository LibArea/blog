<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Admin\ThemeAdminService;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Log;

/**
 * Админка: список тем, установка из ZIP, настройки дизайна и удаление.
 */
final class ThemeController extends Controller
{
    use AdminHelpers;

    /** Список тем и форма установки. */
    public function themes(): string
    {
        $themes = $this->container->themes();

        return $this->adminRender('admin/themes/index', [
            'title' => $this->t('admin.themes_title'),
            'active' => 'themes',
            'items' => $themes->themes(),
            'activeTheme' => $themes->active(),
            'supports' => $themes->supportsMap($themes->active()),
            'values' => $this->container->typedSettings()->withDefaults(),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Установить тему из ZIP (POST). */
    public function install(): void
    {
        $file = $this->request()->getFiles('theme_zip');
        $this->flashAndRedirect($this->service()->install(is_array($file) ? $file : []));
    }

    /** Сохранить настройки вида (POST): акцент, шрифт, ширина, шапка. */
    public function saveDesign(): void
    {
        $result = $this->service()->saveDesign(
            $this->request()->allPost(false),
            $this->request()->getFiles('site_logo'),
            (string) $this->container->requestId()->get()
        );

        if (isset($result['log'])) {
            Log::error($result['log']['message'], $result['log']['context']);
        }

        $this->container->appSession()->setFlash($result['ok'] ? 'admin' : 'admin_error', $result['message']);
        $this->container->appRedirect()->to(route('admin.themes.index') . '#design');
    }

    /** Сбросить оформление к значениям по умолчанию (POST). */
    public function resetDesign(): void
    {
        $this->flashAndRedirect($this->service()->resetDesign(), '#design');
    }

    /** Включить тему (POST). */
    public function activate(): void
    {
        $slug = trim((string) $this->request()->post('slug')->asString());
        $this->flashAndRedirect($this->service()->activate($slug));
    }

    /** Удалить тему (POST). */
    public function delete(): void
    {
        $slug = trim((string) $this->request()->post('slug')->asString());
        $this->flashAndRedirect($this->service()->delete($slug));
    }

    /** @param array{ok: bool, message: string} $result */
    private function flashAndRedirect(array $result, string $fragment = ''): void
    {
        $this->container->appSession()->setFlash($result['ok'] ? 'admin' : 'admin_error', $result['message']);
        $this->container->appRedirect()->to(route('admin.themes.index') . $fragment);
    }

    private function service(): ThemeAdminService
    {
        return new ThemeAdminService(
            $this->container->themes(),
            $this->container->typedSettings(),
            $this->container->auditService(),
            new \App\Services\Themes\ThemeInstaller(
                $this->container->themes(),
                $this->container->auditService(),
            ),
            new \App\Services\Images\ImageProcessor($this->container->typedSettings()),
        );
    }
}
