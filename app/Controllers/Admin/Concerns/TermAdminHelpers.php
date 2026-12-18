<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Concerns;

use App\Models\Post;
use App\Models\Taxonomy;
use App\Models\UserQuery;
use App\Services\Cache\PageCache;
use App\Services\Hooks\Hooks;
use App\Services\Images\ImageProcessor;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Общие сценарии админки категорий и тегов: список, форма, сохранение,
 * удаление, логотип, сброс кэша и валидация полей термина.
 *
 * Требует AdminHelpers (перевод, рендер, JSON) в использующем контроллере.
 */
trait TermAdminHelpers
{
    /** Список терминов таксономии. */
    private function termIndex(string $type, string $base, string $active, string $title, string $publicBase): string
    {
        return $this->adminRender('admin/taxonomy/index', [
            'title' => $title,
            'active' => $active,
            'base' => $base,
            'public_base' => $publicBase,
            'items' => Taxonomy::all($type),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Форма создания/редактирования термина (id = null — создание). */
    private function termForm(string $type, string $base, string $active, string $formTitle, string $publicBase, ?int $id): string
    {
        $term = null;
        if ($id !== null) {
            $term = Taxonomy::find($id);
            if ($term === null || $term['taxonomy'] !== $type) {
                throw new Http404NotFoundException($this->t('error.404.title'));
            }
        }

        $params = [
            'title' => $formTitle,
            'active' => $active,
            'base' => $base,
            'public_base' => $publicBase,
            'term' => $term,
            'colors' => Taxonomy::COLORS,
            'csrf' => Csrf::token(),
        ];

        // Модераторов раздела назначает только тот, у кого есть право
        // управления пользователями (обычно администратор).
        $canManageModerators = $id !== null
            && $type === Taxonomy::CATEGORY
            && Gate::allowsCurrent('user.manage');
        if ($id !== null && $canManageModerators) {
            $params['users'] = UserQuery::forAdminPage('', 500, 0)[0];
            $params['moderatorIds'] = SectionModerators::usersForCategory($id);
        }
        $params['canManageModerators'] = $canManageModerators;

        return $this->adminRender('admin/taxonomy/edit', $params);
    }

    /** Создать термин. */
    private function termStore(string $type, string $base): void
    {
        $data = $this->validateTermData($base, null);
        $termId = Taxonomy::createTaxonomy(
            $type,
            $data['name'],
            $data['slug'],
            $data['description'],
            $data['seo_title'],
            $data['seo_description'],
            $data['color']
        );

        Taxonomy::setLogo($termId, $this->extractTermLogo('', $base . '/' . $termId . '/edit'));

        $this->forgetTermPages($type, null, $data['slug']);
        $this->container->hooks()->doAction(Hooks::TERM_SAVED, $termId, $type, 'created');

        Session::setFlash('admin', $this->t('admin.term_created'));
        Redirect::to($base);
    }

    /** Обновить термин. */
    private function termUpdate(string $type, string $base, int $id): void
    {
        $term = Taxonomy::find($id);
        if ($term === null || $term['taxonomy'] !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $data = $this->validateTermData($base, $id);
        Taxonomy::updateTerm(
            $id,
            $data['name'],
            $data['slug'],
            $data['description'],
            $data['seo_title'],
            $data['seo_description'],
            $data['color']
        );

        Taxonomy::setLogo($id, $this->extractTermLogo((string) ($term['logo_path'] ?? ''), $base . '/' . $id . '/edit'));

        // Модераторы раздела: назначать может только пользователь с правом
        // управления пользователями, иначе поле формы игнорируется.
        if ($type === Taxonomy::CATEGORY && Gate::allowsCurrent('user.manage')) {
            $rawModerators = $this->request()->post('moderators')->value();
            $selected = is_array($rawModerators) ? array_map('intval', $rawModerators) : [];
            $allowed = array_map(
                static fn (array $user): int => (int) $user['id'],
                UserQuery::forAdminPage('', 500, 0)[0]
            );
            $selected = array_values(array_intersect($selected, $allowed));
            SectionModerators::setUsersForCategory($id, $selected);
            Gate::clearCache();
            Audit::log('category.moderators', 'taxonomy', $id, ['user_ids' => $selected]);
        }

        $this->forgetTermPages($type, (string) ($term['slug'] ?? ''), $data['slug']);
        $this->container->hooks()->doAction(Hooks::TERM_SAVED, $id, $type, 'updated');

        Session::setFlash('admin', $this->t('admin.term_saved'));
        Redirect::to($base);
    }

    /** Удалить термин. */
    private function termDelete(string $type, string $base, int $id): void
    {
        $term = Taxonomy::find($id);
        if ($term !== null && $term['taxonomy'] === $type) {
            if (!empty($term['logo_path'])) {
                ImageProcessor::deleteFiles((string) $term['logo_path']);
            }
            Taxonomy::deleteTerm($id);
            $this->forgetTermPages($type, (string) ($term['slug'] ?? ''), null);
            $this->container->hooks()->doAction(Hooks::TERM_DELETED, $id, $type);
            Session::setFlash('admin', $this->t('admin.term_deleted'));
        }

        Redirect::to($base);
    }

    /**
     * Загрузить новый логотип, снять старый или оставить как есть.
     *
     * @param string $existing текущий путь или пустая строка
     */
    private function extractTermLogo(string $existing, string $formPath): ?string
    {
        $file = $this->request()->getFiles('logo');
        $remove = trim((string) $this->request()->post('remove_logo')->asString()) === '1';

        if (is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $size = @getimagesize((string) ($file['tmp_name'] ?? ''));
            if ($size === false || (int) $size[0] < 96 || (int) $size[1] < 96) {
                Session::setFlash('admin_error', $this->t('admin.tax_logo_too_small'));
                Redirect::to($formPath);

                return $existing === '' ? null : $existing;
            }

            try {
                $image = (new ImageProcessor())->storeUpload($file, 'uploads/taxonomies');
            } catch (\Throwable $e) {
                Session::setFlash('admin_error', $e->getMessage());
                Redirect::to($formPath);

                return $existing === '' ? null : $existing;
            }

            if ($existing !== '') {
                ImageProcessor::deleteFiles($existing);
            }

            return (string) $image['path'];
        }

        if ($remove && $existing !== '') {
            ImageProcessor::deleteFiles($existing);

            return null;
        }

        return $existing === '' ? null : $existing;
    }

    /**
     * Сбросить кэш страниц, где видно название и цвет термина.
     *
     * Главная и список категорий показывают термины в ленте и в навигации,
     * поэтому старый цвет жил бы там до истечения TTL.
     */
    private function forgetTermPages(string $type, ?string $oldSlug, ?string $newSlug): void
    {
        $prefix = $type === Taxonomy::TAG ? '/tag/' : '/category/';
        $paths = ['/', $type === Taxonomy::TAG ? '/archive' : '/categories'];

        foreach ([$oldSlug, $newSlug] as $slug) {
            if ($slug !== null && $slug !== '') {
                $paths[] = $prefix . $slug;
            }
        }

        PageCache::forget($paths);
    }

    /**
     * Валидация данных термина таксономии из POST.
     *
     * @return array{name:string,slug:string,description:?string,seo_title:?string,seo_description:?string,color:?string}
     */
    private function validateTermData(string $base, ?int $id): array
    {
        $formPath = $id === null ? $base . '/create' : $base . '/' . $id . '/edit';

        $name = trim((string) $this->request()->post('name')->asString());
        $slug = trim((string) $this->request()->post('slug')->asString());
        $description = trim((string) $this->request()->post('description')->asString());
        $seoTitle = trim((string) $this->request()->post('seo_title')->asString());
        $seoDescription = trim((string) $this->request()->post('seo_description')->asString());
        $color = Taxonomy::normalizeColor((string) $this->request()->post('color')->asString());

        if (mb_strlen($name) < 2) {
            Session::setFlash('admin_error', $this->t('admin.name_min_length'));
            Redirect::to($formPath);
        }

        $slug = Post::makeSlug($slug !== '' ? $slug : $name);
        if (Taxonomy::slugExists($slug, $id)) {
            Session::setFlash('admin_error', $this->t('admin.slug_taken'));
            Redirect::to($formPath);
        }

        return [
            'name' => mb_substr($name, 0, 100),
            'slug' => mb_substr($slug, 0, 180),
            'description' => $description === '' ? null : mb_substr($description, 0, 255),
            'seo_title' => $seoTitle === '' ? null : mb_substr($seoTitle, 0, 191),
            'seo_description' => $seoDescription === '' ? null : mb_substr($seoDescription, 0, 255),
            'color' => $color,
        ];
    }
}
