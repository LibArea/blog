<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Profile\ProfileFields;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;

/**
 * Админка: дополнительные поля профиля — список, сохранение и удаление.
 */
final class ProfileFieldController extends Controller
{
    use AdminHelpers;

    /** Дополнительные поля профиля: список и форма добавления. */
    public function profileFields(): string
    {
        return $this->adminRender('admin/users/profile-fields', [
            'title' => $this->t('admin.profile_fields_title'),
            'active' => 'users',
            'fields' => array_values(ProfileFields::schema()),
            'builtin' => ProfileFields::builtinFields(),
            'types' => ProfileFields::TYPES,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Добавить поле профиля или обновить существующее (POST). */
    public function profileFieldSave(): void
    {
        $error = ProfileFields::upsert([
            'key' => (string) $this->request()->post('key')->asString(),
            'label' => (string) $this->request()->post('label')->asString(),
            'type' => (string) $this->request()->post('type')->asString(),
            'options' => preg_split('/[\r\n,]+/u', (string) $this->request()->post('options')->asString()) ?: [],
            'required' => $this->request()->post('required')->asString() === '1',
            'public' => $this->request()->post('public')->asString() === '1',
        ]);

        $this->container->appSession()->setFlash(
            $error === '' ? 'admin' : 'admin_error',
            $this->t($error === '' ? 'admin.profile_field_saved' : $error)
        );

        $this->container->appRedirect()->to(route('admin.users.profile-fields.index'));
    }

    /** Удалить поле профиля и его значения (POST). */
    public function profileFieldDelete(): void
    {
        $this->container->profileFields()->remove(trim((string) $this->request()->post('key')->asString()));
        $this->container->appSession()->setFlash('admin', $this->t('admin.profile_field_deleted'));

        $this->container->appRedirect()->to(route('admin.users.profile-fields.index'));
    }
}
