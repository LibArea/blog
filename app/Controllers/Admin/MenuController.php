<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\MenuItem;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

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
            'items' => MenuItem::all(),
            'fallback_links' => true,
        ]);
    }







    /** Добавить пункт меню. */
    public function menuStore(): void
    {
        if (!$this->validCsrf('/admin/menu')) {
            return;
        }

        $label = mb_substr(trim((string) $this->request()->post('label')->asString()), 0, 100);
        $url = mb_substr(trim((string) $this->request()->post('url')->asString()), 0, 255);

        if ($label === '') {
            Session::setFlash('admin_error', $this->t('admin.menu_label_required'));
        } else {
            $id = MenuItem::create($label, MenuItem::safeUrl($url));
            Audit::log('menu.create', 'menu', $id, ['label' => $label, 'url' => $url]);
            Session::setFlash('admin', $this->t('admin.menu_added'));
        }

        Redirect::to('/admin/menu');
    }







    /** Изменить пункт меню. */
    public function menuUpdate(int $id): void
    {
        if (!$this->validCsrf('/admin/menu')) {
            return;
        }

        $item = MenuItem::find($id);
        $label = mb_substr(trim((string) $this->request()->post('label')->asString()), 0, 100);
        $url = mb_substr(trim((string) $this->request()->post('url')->asString()), 0, 255);
        $active = trim((string) $this->request()->post('is_active')->asString()) === '1';

        if ($item === null) {
            Session::setFlash('admin_error', $this->t('admin.menu_item_not_found'));
        } elseif ($label === '') {
            Session::setFlash('admin_error', $this->t('admin.menu_label_empty'));
        } else {
            MenuItem::update($id, $label, MenuItem::safeUrl($url), $active);
            Audit::log('menu.update', 'menu', $id, ['label' => $label, 'active' => $active]);
            Session::setFlash('admin', $this->t('admin.menu_saved'));
        }

        Redirect::to('/admin/menu');
    }







    /** Удалить пункт меню. */
    public function menuDelete(int $id): void
    {
        if (!$this->validCsrf('/admin/menu')) {
            return;
        }

        MenuItem::delete($id);
        Audit::log('menu.delete', 'menu', $id);
        Session::setFlash('admin', $this->t('admin.menu_deleted'));

        Redirect::to('/admin/menu');
    }







    /** Передвинуть пункт меню выше или ниже. */
    public function menuMove(int $id): void
    {
        if (!$this->validCsrf('/admin/menu')) {
            return;
        }

        $direction = trim((string) $this->request()->post('direction')->asString()) === 'up' ? -1 : 1;
        MenuItem::move($id, $direction);

        Redirect::to('/admin/menu');
    }
}
