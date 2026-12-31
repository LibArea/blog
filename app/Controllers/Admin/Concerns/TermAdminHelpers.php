<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Concerns;

use App\Models\Entry;
use App\Models\Taxonomy;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\Hooks\Hooks;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\Locales;
use App\Services\Images\ImageProcessor;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use Hleb\Http404NotFoundException;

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
        $localeFilter = $this->adminLocaleFilter();
        $missing = $localeFilter === 'missing';
        $locale = $localeFilter === 'all' || $localeFilter === '' ? null : ($missing ? ContentI18n::defaultLocale() : $localeFilter);
        $items = $this->container->taxonomy()->allForAdmin($type, $locale, $missing);

        return $this->adminRender('admin/taxonomy/index', [
            'title' => $title,
            'active' => $active,
            'base' => $base,
            'localeFilter' => $localeFilter,
            'contentLocales' => ContentI18n::contentLocales(),
            'translationsEnabled' => ContentI18n::enabled() && count(ContentI18n::contentLocales()) > 1,
            'create_route' => $type === Taxonomy::TAG ? 'admin.tags.create' : 'admin.categories.create',
            'edit_route' => $type === Taxonomy::TAG ? 'admin.tags.edit' : 'admin.categories.edit',
            'delete_route' => $type === Taxonomy::TAG ? 'admin.tags.delete' : 'admin.categories.delete',
            'public_base' => $publicBase,
            'items' => $items,
            'translationLocalesByGroup' => $this->container->taxonomy()->translationLocalesByGroup($items, $type),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Форма создания/редактирования термина (id = null — создание). */
    private function termForm(string $type, string $base, string $active, string $formTitle, string $publicBase, ?int $id): string
    {
        $term = null;
        if ($id !== null) {
            $term = $this->container->taxonomy()->find($id);
            if ($term === null || $term['taxonomy'] !== $type) {
                throw new Http404NotFoundException($this->t('error.404.title'));
            }
        }

        $translationContext = $this->termTranslationContext($type, $term);
        $justTranslated = (string) ($this->request()->get('new')?->asString() ?? '') === '1';

        $params = [
            'title' => $formTitle,
            'active' => $active,
            'base' => $base,
            'store_route' => $type === Taxonomy::TAG ? 'admin.tags.store' : 'admin.categories.store',
            'update_route' => $type === Taxonomy::TAG ? 'admin.tags.update' : 'admin.categories.update',
            'translate_route' => $type === Taxonomy::TAG ? 'admin.tags.translate' : 'admin.categories.translate',
            'edit_route' => $type === Taxonomy::TAG ? 'admin.tags.edit' : 'admin.categories.edit',
            'public_base' => $publicBase,
            'term' => $term,
            'colors' => Taxonomy::COLORS,
            'csrf' => Csrf::token(),
            // «Отмена» обязана вести к тому же языковому фильтру списка, откуда открыли форму.
            'back_url' => $this->adminLocaleUrl($base, (string) ($translationContext['contentLocale'] ?? '')),
            'justTranslated' => $justTranslated,
            ...$translationContext,
        ];

        // Модераторов раздела назначает только тот, у кого есть право
        // управления пользователями (обычно администратор).
        $canManageModerators = $id !== null
            && $type === Taxonomy::CATEGORY
            && $this->container->gate()->allowsCurrent('user.manage');
        if ($id !== null && $canManageModerators) {
            $params['users'] = $this->container->userQuery()->forAdminPage('', 500, 0)[0];
            $params['moderatorIds'] = $this->container->sectionModerators()->usersForCategory($id);
        }
        $params['canManageModerators'] = $canManageModerators;

        return $this->adminRender('admin/taxonomy/edit', $params);
    }

    /** Создать термин. */
    private function termStore(string $type, string $base): void
    {
        $data = $this->validateTermData($type, null);
        $termId = $this->container->taxonomy()->createTaxonomy(
            $type,
            $data['name'],
            $data['slug'],
            $data['description'],
            $data['seo_title'],
            $data['seo_description'],
            $data['color'],
            $data['locale']
        );

        $this->container->taxonomy()->setLogo($termId, $this->extractTermLogo('', $this->termEditUrl($type, $termId)));

        $this->forgetTermPages($type, null, $data['slug'], $termId);
        $this->container->hooks()->doAction(Hooks::TERM_SAVED, $termId, $type, 'created');

        $this->container->appSession()->setFlash('admin', $this->t('admin.term_created'));
        $this->container->appRedirect()->to($this->adminLocaleUrl($base, $data['locale']));
    }

    /** Обновить термин. */
    private function termUpdate(string $type, string $base, int $id): void
    {
        $term = $this->container->taxonomy()->find($id);
        if ($term === null || $term['taxonomy'] !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $data = $this->validateTermData($type, $id);
        $this->container->taxonomy()->updateTerm(
            $id,
            $data['name'],
            $data['slug'],
            $data['description'],
            $data['seo_title'],
            $data['seo_description'],
            $data['color']
        );

        $this->container->taxonomy()->setLogo($id, $this->extractTermLogo((string) ($term['logo_path'] ?? ''), $this->termEditUrl($type, $id)));

        // Модераторы раздела: назначать может только пользователь с правом
        // управления пользователями, иначе поле формы игнорируется.
        if ($type === Taxonomy::CATEGORY && $this->container->gate()->allowsCurrent('user.manage')) {
            $rawModerators = $this->request()->post('moderators')->value();
            $selected = is_array($rawModerators) ? array_map('intval', $rawModerators) : [];
            $allowed = array_map(
                static fn (array $user): int => (int) $user['id'],
                $this->container->userQuery()->forAdminPage('', 500, 0)[0]
            );
            $selected = array_values(array_intersect($selected, $allowed));
            $this->container->sectionModerators()->setUsersForCategory($id, $selected);
            Gate::clearCache();
            $this->container->auditService()->log('category.moderators', 'taxonomy', $id, ['user_ids' => $selected]);
        }

        $this->forgetTermPages($type, (string) ($term['slug'] ?? ''), $data['slug'], $id);
        $this->container->hooks()->doAction(Hooks::TERM_SAVED, $id, $type, 'updated');

        $this->container->appSession()->setFlash('admin', $this->t('admin.term_saved'));
        $this->container->appRedirect()->to($this->adminLocaleUrl($base, (string) ($term['locale'] ?? '')));
    }

    /** Удалить термин. */
    private function termDelete(string $type, string $base, int $id): void
    {
        $term = $this->container->taxonomy()->find($id);
        if ($term !== null && $term['taxonomy'] === $type) {
            if (!empty($term['logo_path'])) {
                ImageProcessor::deleteFiles((string) $term['logo_path']);
            }
            $group = (string) ($term['translation_group'] ?? '');
            $this->container->taxonomy()->deleteTerm($id);
            $this->forgetTermPages($type, (string) ($term['slug'] ?? ''), null, $id, $group);
            $this->container->hooks()->doAction(Hooks::TERM_DELETED, $id, $type);
            $this->container->appSession()->setFlash('admin', $this->t('admin.term_deleted'));
        }

        $this->container->appRedirect()->to($this->adminLocaleUrl($base, (string) ($term['locale'] ?? '')));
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
                $this->container->appSession()->setFlash('admin_error', $this->t('admin.tax_logo_too_small'));
                $this->container->appRedirect()->to($formPath);

                return $existing === '' ? null : $existing;
            }

            try {
                $image = (new ImageProcessor($this->container->typedSettings()))->storeUpload($file, 'uploads/taxonomies');
            } catch (\Throwable $e) {
                $this->container->appSession()->setFlash('admin_error', $e->getMessage());
                $this->container->appRedirect()->to($formPath);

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
    private function termCreateUrl(string $type): string
    {
        return route($type === Taxonomy::TAG ? 'admin.tags.create' : 'admin.categories.create');
    }

    private function termEditUrl(string $type, int $id): string
    {
        return route($type === Taxonomy::TAG ? 'admin.tags.edit' : 'admin.categories.edit', ['id' => $id]);
    }

    private function forgetTermPages(string $type, ?string $oldSlug, ?string $newSlug, ?int $id = null, ?string $group = null): void
    {
        $rows = [];
        $term = $id !== null ? $this->container->taxonomy()->find($id) : null;
        $group = $group ?? (string) ($term['translation_group'] ?? '');
        if ($group !== '') {
            $rows = $this->container->taxonomy()->translationsForGroup($group, $type);
        }
        if ($term !== null) {
            $rows[] = ['id' => (int) $term['id'], 'slug' => (string) $term['slug']];
        } elseif ($id !== null) {
            $rows[] = ['id' => $id, 'slug' => (string) ($oldSlug ?? $newSlug ?? '')];
        }
        PageCache::forgetTags(CacheInvalidator::forTermGroup($type, $rows, $oldSlug, $newSlug));
    }

    /**
     * Контекст языков и переводов для формы термина.
     *
     * @param array<string, mixed>|null $term
     * @return array<string, mixed>
     */
    private function termTranslationContext(string $type, ?array $term): array
    {
        $enabled = ContentI18n::enabled();
        $locales = ContentI18n::contentLocales();
        $default = ContentI18n::defaultLocale();
        $locale = Locales::canonical((string) ($term['locale'] ?? '')) ?? $default;
        $group = (string) ($term['translation_group'] ?? '');
        $translations = $enabled && $group !== '' && $term !== null
            ? $this->container->taxonomy()->translationsForGroup($group, $type)
            : [];
        $byLocale = [];
        foreach ($translations as $translation) {
            $byLocale[(string) $translation['locale']] = $translation;
        }

        return [
            'translationsEnabled' => $enabled && count($locales) > 1,
            'contentLocales' => $locales,
            'contentDefaultLocale' => $default,
            'contentLocale' => $locale,
            'translationsByLocale' => $byLocale,
        ];
    }

    /** Создать черновик перевода термина (POST). */
    private function termTranslate(string $type, int $id): void
    {
        $term = $this->container->taxonomy()->find($id);
        if ($term === null || $term['taxonomy'] !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
        $back = $this->termEditUrl($type, $id);
        if (!ContentI18n::enabled()) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.translations_disabled'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $locale = Locales::canonical((string) $this->request()->post('locale')->asString());
        if ($locale === null || !in_array($locale, ContentI18n::contentLocales(), true)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.translation_locale_invalid'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $group = $this->container->taxonomy()->ensureTranslationGroup($id);
        $existing = $this->container->taxonomy()->translationInGroup($group, $type, $locale);
        if ($existing !== null) {
            $this->container->appSession()->setFlash('admin', $this->t('admin.translation_exists'));
            $this->container->appRedirect()->to($this->termEditUrl($type, (int) $existing['id']));

            return;
        }

        $newId = $this->container->taxonomy()->createTaxonomy(
            $type,
            (string) $term['name'],
            (string) $term['slug'],
            $term['description'] ?? null,
            $term['seo_title'] ?? null,
            $term['seo_description'] ?? null,
            $term['color'] ?? null,
            $locale,
            $group
        );
        $this->container->auditService()->log('taxonomy.translate', 'taxonomy', $newId, ['source_id' => $id, 'locale' => $locale]);
        $this->forgetTermPages($type, (string) $term['slug'], (string) $term['slug'], $newId, $group);
        $this->container->hooks()->doAction(Hooks::TERM_SAVED, $newId, $type, 'created');
        $this->container->appSession()->setFlash('admin', $this->t('admin.translation_created'));
        // `?new=1` — форма открытия подсказкой о скопированных полях и фокусом на названии.
        $this->container->appRedirect()->to($this->termEditUrl($type, $newId) . '?new=1');
    }

    /**
     * Валидация данных термина таксономии из POST.
     *
     * @return array{name:string,slug:string,description:?string,seo_title:?string,seo_description:?string,color:?string,locale:string}
     */
    private function validateTermData(string $type, ?int $id): array
    {
        $formPath = $id === null ? $this->termCreateUrl($type) : $this->termEditUrl($type, $id);
        $existing = $id !== null ? $this->container->taxonomy()->find($id) : null;

        $name = trim((string) $this->request()->post('name')->asString());
        $slug = trim((string) $this->request()->post('slug')->asString());
        $description = trim((string) $this->request()->post('description')->asString());
        $seoTitle = trim((string) $this->request()->post('seo_title')->asString());
        $seoDescription = trim((string) $this->request()->post('seo_description')->asString());
        $color = Taxonomy::normalizeColor((string) $this->request()->post('color')->asString());

        $allowedLocales = ContentI18n::contentLocales();
        if ($existing !== null) {
            $locale = Locales::canonical((string) ($existing['locale'] ?? '')) ?? ContentI18n::defaultLocale();
            if (!in_array($locale, $allowedLocales, true)) {
                $locale = ContentI18n::defaultLocale();
            }
        } else {
            $locale = Locales::canonical((string) $this->request()->post('locale')->asString());
            if ($locale === null || !in_array($locale, $allowedLocales, true)) {
                $locale = ContentI18n::defaultLocale();
            }
        }

        if (mb_strlen($name) < 2) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.name_min_length'));
            $this->container->appRedirect()->to($formPath);
        }

        $slug = Entry::makeSlug($slug !== '' ? $slug : $name);
        if ($this->container->taxonomy()->slugExists($slug, $id, $locale, $type)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.slug_taken'));
            $this->container->appRedirect()->to($formPath);
        }

        return [
            'name' => mb_substr($name, 0, 100),
            'slug' => mb_substr($slug, 0, 180),
            'description' => $description === '' ? null : mb_substr($description, 0, 255),
            'seo_title' => $seoTitle === '' ? null : mb_substr($seoTitle, 0, 191),
            'seo_description' => $seoDescription === '' ? null : mb_substr($seoDescription, 0, 255),
            'color' => $color,
            'locale' => $locale,
        ];
    }
}
