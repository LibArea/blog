<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Controllers\Admin\Concerns\TermAdminHelpers;
use App\Models\Taxonomy;
use Hleb\Base\Controller;

/**
 * Админка категорий: список, создание, редактирование, удаление.
 */
final class CategoryController extends Controller
{
    use AdminHelpers;
    use TermAdminHelpers;

    /** Категории: список. */
    public function categories(): string
    {
        return $this->termIndex(
            Taxonomy::CATEGORY,
            route('admin.categories.index'),
            'categories',
            $this->t('admin.categories_title'),
            '/category'
        );
    }

    /** Форма создания категории. */
    public function categoryCreate(): string
    {
        return $this->termForm(
            Taxonomy::CATEGORY,
            route('admin.categories.index'),
            'categories',
            $this->t('admin.category_new_title'),
            '/category',
            null
        );
    }

    /** Сохранить новую категорию (POST). */
    public function categoryStore(): void
    {
        $this->termStore(Taxonomy::CATEGORY, route('admin.categories.index'));
    }

    /** Форма редактирования категории. */
    public function categoryEdit(int $id): string
    {
        return $this->termForm(
            Taxonomy::CATEGORY,
            route('admin.categories.index'),
            'categories',
            $this->t('admin.category_edit_title'),
            '/category',
            $id
        );
    }

    /** Обновить категорию (POST). */
    public function categoryUpdate(int $id): void
    {
        $this->termUpdate(Taxonomy::CATEGORY, route('admin.categories.index'), $id);
    }

    /** Создать перевод категории (POST). */
    public function categoryTranslate(int $id): void
    {
        $this->termTranslate(Taxonomy::CATEGORY, $id);
    }

    /** Удалить категорию (POST). */
    public function categoryDelete(int $id): void
    {
        $this->termDelete(Taxonomy::CATEGORY, route('admin.categories.index'), $id);
    }
}
