<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\MenuItem;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;

/**
 * Админка: пункты меню сайта.
 */
final class MenuController extends Controller
{
    use AdminHelpers;

    /**
     * Меню сайта: пункты, которые тема выводит в шапке.
     */
    public function menu(): string
    {
        return $this->adminRender('admin/menu/index', [
            'title' => $this->t('admin.menu_title'),
            'active' => 'menu',
            'csrf' => Csrf::token(),
            'items' => $this->container->menuItem()->all(),
            'fallback_links' => true,
        ]);
    }







    /** Добавить пункт меню. */
    public function menuStore(): void
    {

        $label = mb_substr(trim((string) $this->request()->post('label')->asString()), 0, 100);
        $url = mb_substr(trim((string) $this->request()->post('url')->asString()), 0, 255);

        if ($label === '') {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.menu_label_required'));
        } else {
            $id = $this->container->menuItem()->create($label, MenuItem::safeUrl($url));
            $this->container->auditService()->log('menu.create', 'menu', $id, ['label' => $label, 'url' => $url]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.menu_added'));
        }

        $this->container->appRedirect()->to(route('admin.menu.index'));
    }







    /** Изменить пункт меню. */
    public function menuUpdate(int $id): void
    {

        $item = $this->container->menuItem()->find($id);
        $label = mb_substr(trim((string) $this->request()->post('label')->asString()), 0, 100);
        $url = mb_substr(trim((string) $this->request()->post('url')->asString()), 0, 255);
        $active = trim((string) $this->request()->post('is_active')->asString()) === '1';

        if ($item === null) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.menu_item_not_found'));
        } elseif ($label === '') {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.menu_label_empty'));
        } else {
            $this->container->menuItem()->update($id, $label, MenuItem::safeUrl($url), $active);
            $this->container->auditService()->log('menu.update', 'menu', $id, ['label' => $label, 'active' => $active]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.menu_saved'));
        }

        $this->container->appRedirect()->to(route('admin.menu.index'));
    }







    /** Удалить пункт меню. */
    public function menuDelete(int $id): void
    {

        $this->container->menuItem()->delete($id);
        $this->container->auditService()->log('menu.delete', 'menu', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.menu_deleted'));

        $this->container->appRedirect()->to(route('admin.menu.index'));
    }







    /** Передвинуть пункт меню выше или ниже. */
    public function menuMove(int $id): void
    {

        $direction = trim((string) $this->request()->post('direction')->asString()) === 'up' ? -1 : 1;
        $this->container->menuItem()->move($id, $direction);

        $this->container->appRedirect()->to(route('admin.menu.index'));
    }
}
