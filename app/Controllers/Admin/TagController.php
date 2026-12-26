<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Controllers\Admin\Concerns\TermAdminHelpers;
use App\Models\Taxonomy;
use App\Services\Http\BinaryResponse;
use Hleb\Base\Controller;

/**
 * Админка тегов: список, подсказки, создание, редактирование, удаление.
 */
final class TagController extends Controller
{
    use AdminHelpers;
    use TermAdminHelpers;

    /** Теги: список. */
    public function tags(): string
    {
        return $this->termIndex(
            Taxonomy::TAG,
            route('admin.tags.index'),
            'tags',
            $this->t('admin.tags_title'),
            '/tag'
        );
    }

    /** Подсказки тегов для поля ввода (JSON). */
    public function tagsSuggest(): string
    {
        $query = trim((string) $this->request()->get('q')?->asString());

        $localeFilter = $this->adminLocaleFilter();
        $locale = $localeFilter !== '' && $localeFilter !== 'all' ? $localeFilter : null;

        $items = [];
        foreach ($this->container->taxonomy()->suggestTags($query, 8, $locale) as $row) {
            $items[] = [
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
                'count' => (int) $row['cnt'],
            ];
        }

        BinaryResponse::send(
            $this->json(['items' => $items]),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    /** Форма создания тега. */
    public function tagCreate(): string
    {
        return $this->termForm(
            Taxonomy::TAG,
            route('admin.tags.index'),
            'tags',
            $this->t('admin.tag_new_title'),
            '/tag',
            null
        );
    }

    /** Сохранить новый тег (POST). */
    public function tagStore(): void
    {
        $this->termStore(Taxonomy::TAG, route('admin.tags.index'));
    }

    /** Форма редактирования тега. */
    public function tagEdit(int $id): string
    {
        return $this->termForm(
            Taxonomy::TAG,
            route('admin.tags.index'),
            'tags',
            $this->t('admin.tag_edit_title'),
            '/tag',
            $id
        );
    }

    /** Обновить тег (POST). */
    public function tagUpdate(int $id): void
    {
        $this->termUpdate(Taxonomy::TAG, route('admin.tags.index'), $id);
    }

    /** Создать перевод тега (POST). */
    public function tagTranslate(int $id): void
    {
        $this->termTranslate(Taxonomy::TAG, $id);
    }

    /** Удалить тег (POST). */
    public function tagDelete(int $id): void
    {
        $this->termDelete(Taxonomy::TAG, route('admin.tags.index'), $id);
    }
}
