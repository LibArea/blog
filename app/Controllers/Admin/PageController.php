<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\I18n\ContentI18n;
use App\Services\Content\EntryTypes;
use App\Services\Pagination\Paginator;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\ContentPolicy;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Админка: публичные страницы — список, создание, правка, удаление,
 * синхронизация пункта меню и отложенная публикация.
 */
final class PageController extends Controller
{
    use AdminHelpers;

    /** Список публичных страниц с пагинацией и корзиной. */
    public function pagesList(): string
    {
        $limit = 50;
        $userId = (int) ($this->container->auth())->id();
        $managesAll = $this->container->contentPolicy()->canManageType('page', $userId);
        $authorId = $managesAll ? null : $userId;
        $sectionIds = $managesAll ? [] : $this->container->contentPolicy()->moderatedCategoryIds($userId);
        $localeFilter = $this->adminLocaleFilter();
        $missing = $localeFilter === 'missing';
        $locale = $localeFilter === 'all' || $localeFilter === '' ? null : ($missing ? ContentI18n::defaultLocale() : $localeFilter);
        $params = $this->adminListParams('page', $limit);
        $query = $params['query'];
        $status = $params['status'];
        $deleted = $status === 'deleted';

        if ($deleted) {
            [$pages, $total] = $this->container->entryAdminQuery()->trashedPage($limit, $params['offset'], $authorId, 'page', $sectionIds, $locale, $missing);
        } else {
            [$pages, $total] = $this->container->entryAdminQuery()->adminPage('page', $query, $status, $limit, $params['offset'], $authorId, $sectionIds, $locale, $missing);
        }

        return $this->adminRender('admin/pages/index', [
            'title' => $this->t('admin.pages_title'),
            'active' => 'pages',
            'pages' => $pages,
            'query' => $query,
            'status' => $status,
            'total' => $total,
            'page' => $params['page'],
            'last_page' => Paginator::lastPageFor($total, $limit),
            'hasMore' => count($pages) === $limit,
            'counts' => $this->container->entryAdminQuery()->adminCounts('page', $authorId, $sectionIds, $locale, $missing),
            'localeFilter' => $localeFilter,
            'contentLocales' => ContentI18n::contentLocales(),
            'translationsEnabled' => ContentI18n::enabled() && count(ContentI18n::contentLocales()) > 1,
            'translationLocalesByGroup' => $this->container->entryAdminQuery()->translationLocalesByGroup($pages, 'page'),
            'csrf' => Csrf::token(),
        ]);
    }





    /** Форма новой страницы. */
    public function pageCreate(): string
    {
        $this->authorizeCreate('page');

        $preset = trim((string) ($this->request()->get('preset')?->asString() ?? ''));
        $isPrivacy = $preset === 'privacy';

        return $this->adminRender('admin/pages/edit', [
            'title' => $this->t('admin.page_create_title'),
            'active' => 'pages',
            'page' => null,
            'preset' => $isPrivacy ? 'privacy' : '',
            'presetTitle' => $isPrivacy ? 'Политика обработки персональных данных' : '',
            'presetSlug' => $isPrivacy ? 'privacy' : '',
            'presetContent' => $isPrivacy ? json_encode([
                'time' => 0,
                'blocks' => [
                    ['type' => 'header', 'data' => ['text' => '1. Оператор', 'level' => 2]],
                    ['type' => 'paragraph', 'data' => ['text' => 'Укажите название оператора, ИНН и контакт для обращений.']],
                    ['type' => 'header', 'data' => ['text' => '2. Какие данные обрабатываются', 'level' => 2]],
                    ['type' => 'paragraph', 'data' => ['text' => 'Перечислите данные, которые собирает сайт: формы, комментарии, аккаунты, аналитика.']],
                    ['type' => 'header', 'data' => ['text' => '3. Cookie и сторонние сервисы', 'level' => 2]],
                    ['type' => 'paragraph', 'data' => ['text' => 'Перечислите cookie: необходимые (сессия, защита форм, mts_consent, капча), аналитические (Яндекс.Метрика, Google Analytics) и рекламные, если они есть. Укажите третьи стороны и сроки хранения. Аналитика подключается только после согласия посетителя.']],
                    ['type' => 'header', 'data' => ['text' => '4. Согласие и отзыв', 'level' => 2]],
                    ['type' => 'paragraph', 'data' => ['text' => 'Опишите, как посетитель принимает и отзывает согласие: баннер на сайте, ссылка «Настройки cookies» в подвале, контакт для обращений.']],
                    ['type' => 'header', 'data' => ['text' => '5. Сроки и права', 'level' => 2]],
                    ['type' => 'paragraph', 'data' => ['text' => 'Укажите сроки хранения, порядок отзыва согласия и контакт для обращений.']],
                ],
                'version' => '2.28.2',
            ], JSON_UNESCAPED_UNICODE) : '',
            ...$this->contentFormContext(),
            ...$this->translationContext(),
        ]);
    }





    /** Сохранить новую страницу. */
    public function pageStore(): void
    {
        $this->authorizeCreate('page');

        if (!$this->allowCreateRate('page', route('admin.pages.create'))) {
            return;
        }

        $data = $this->forms()->validatePageData();

        $id = $this->container->database()->transaction(function () use ($data): int {
            $id = $this->container->entry()->createPost(array_merge($data, [
                'type' => 'page',
                'author_id' => ($this->container->auth())->id(),
            ]));
            $this->forms()->syncPageMenu($id, $data);
            $this->container->entryAuthor()->sync($id, (array) $this->request()->post('co_authors')->value(), (int) ($this->container->auth())->id());

            return $id;
        });

        $this->invalidatePostGroup($id);
        $this->container->auditService()->log('page.create', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.page_created'));
        $this->container->appRedirect()->to(route('admin.pages.edit', ['id' => $id]));
    }





    /** Форма редактирования страницы. */
    public function pageEdit(int $id): string
    {
        $page = $this->container->entryAdminQuery()->findForEdit($id);

        if ($page === null || ($page['type'] ?? '') !== 'page') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($page);

        $group = trim((string) ($page['translation_group'] ?? ''));
        $inMenu = $group !== '' && $this->container->menuItem()->findByGroup($group) !== null;

        return $this->adminRender('admin/pages/edit', [
            'title' => $this->t('admin.page_edit_title'),
            'active' => 'pages',
            'page' => $page,
            'in_menu' => $inMenu,
            'autosave' => $this->container->entryAutosave()->get($id, (int) ($this->container->auth())->id()),
            'preview_url' => $this->container->entry()->previewUrl($id),
            ...$this->contentFormContext($id),
            ...$this->translationContext($page),
        ]);
    }





    /** Обновить страницу. */
    public function pageUpdate(int $id): void
    {
        $page = $this->container->entryAdminQuery()->findForEdit($id);

        if ($page === null || ($page['type'] ?? '') !== 'page') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($page);

        $forms = $this->forms();
        $data = $forms->validatePageData($id);

        // Если поле редактора вообще не передано, сохраняем прежнее тело.
        // Пустой ответ и явную очистку разбирает EntryFormService.
        if ($forms->contentState() === 'absent' && (string) ($page['content_json'] ?? '') !== '') {
            $data['content_json'] = $page['content_json'];
        }

        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;
        $userId = (int) ($this->container->auth())->id();

        $updated = $this->container->database()->transaction(function () use ($id, $data, $page, $expectedVersion, $forms): bool {
            $oldSlug = (string) $page['slug'];
            if (!$this->container->entry()->updatePost($id, array_merge($data, ['type' => 'page']), $expectedVersion)) {
                return false;
            }
            $this->container->entrySlug()->remember($id, $oldSlug, (string) $data['slug'], (string) ($data['locale'] ?? $page['locale'] ?? ''));
            $forms->syncPageMenu($id, $data);
            $this->container->entryAuthor()->sync($id, (array) $this->request()->post('co_authors')->value(), (int) ($page['author_id'] ?? 0));

            return true;
        });

        if (!$updated) {
            ($this->container->entryAdminService($forms))->saveConflictAutosave($id, $data, $userId);
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.post_version_conflict'));
            $this->container->appRedirect()->to(route('admin.pages.edit', ['id' => $id]));

            return;
        }

        $this->container->entryAutosave()->clear($id, $userId);
        $this->invalidatePostGroup($id);
        $this->container->auditService()->log('page.update', 'post', $id);
        $savedMessage = $this->t('admin.page_saved');
        if ($forms->contentState() === 'clear') {
            $savedMessage .= ' ' . $this->t('admin.content_cleared');
        }
        $this->container->appSession()->setFlash('admin', $savedMessage);
        $this->container->appRedirect()->to(route('admin.pages.edit', ['id' => $id]));
    }





    /** Сбросить кэш всех переводов страницы. */
    private function invalidatePostGroup(int $id): void
    {
        $row = $this->container->entryAdminQuery()->findForEdit($id);
        if ($row !== null) {
            PageCache::forgetTags(CacheInvalidator::forPostGroup($this->container->entryAdminQuery()->translationGroupIds($row)));
        }
    }

    /** Создать черновик перевода страницы (POST). */
    public function pageTranslate(int $id): void
    {
        $page = $this->container->entryAdminQuery()->findForEdit($id);
        if ($page === null || (string) ($page['type'] ?? '') !== 'page') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
        $this->authorizePost($page);
        $this->authorizeCreate('page');

        $locale = trim((string) $this->request()->post('locale')->asString());
        if (!ContentI18n::enabled()) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.translations_disabled'));
            $this->container->appRedirect()->to(route('admin.pages.edit', ['id' => $id]));

            return;
        }

        try {
            $result = ($this->container->entryAdminService($this->forms()))->createTranslation($id, $locale, (int) ($this->container->auth())->id());
        } catch (\InvalidArgumentException) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.translation_locale_invalid'));
            $this->container->appRedirect()->to(route('admin.pages.edit', ['id' => $id]));

            return;
        }

        if ($result['id'] < 1) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
        $this->container->auditService()->log('page.translate', 'post', $result['id'], ['source_id' => $id, 'locale' => $locale, 'created' => $result['created']]);
        $this->container->appSession()->setFlash('admin', $this->t($result['created'] ? 'admin.translation_created' : 'admin.translation_exists'));
        $this->container->appRedirect()->to(route('admin.pages.edit', ['id' => $result['id']]));
    }

    /** Удалить страницу (в корзину). */
    public function pageDestroy(int $id): void
    {

        $this->authorizeRecordOfType($id, 'page');

        $page = $this->container->entryAdminQuery()->findForEdit($id);
        if ($page !== null) {
            $group = trim((string) ($page['translation_group'] ?? ''));
            if ($group !== '') {
                $remaining = array_filter(
                    $this->container->entryAdminQuery()->translationsForGroup($group, 'page'),
                    static fn (array $row): bool => (int) ($row['id'] ?? 0) !== $id
                );
                if ($remaining === []) {
                    $item = $this->container->menuItem()->findByGroup($group);
                    if ($item !== null) {
                        $this->container->menuItem()->update((int) $item['id'], (string) $item['label'], (string) $item['url'], false);
                    }
                }
            }
        }

        $this->container->entry()->softDelete($id);
        $this->container->auditService()->log('page.delete', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.page_deleted'));
        $this->container->appRedirect()->to(route('admin.pages.index'));
    }

    /** Восстановить страницу из корзины (POST). */
    public function pageRestore(int $id): void
    {
        $this->authorizeRecordOfType($id, 'page');

        $this->container->entry()->restore($id);
        $page = $this->container->entryAdminQuery()->findForEdit($id);
        if ($page !== null) {
            $group = trim((string) ($page['translation_group'] ?? ''));
            if ($group !== '') {
                $item = $this->container->menuItem()->findByGroup($group);
                if ($item !== null && !(int) $item['is_active']) {
                    $this->container->menuItem()->update((int) $item['id'], (string) $item['label'], (string) $item['url'], true);
                }
            }
        }
        $this->invalidatePostGroup($id);
        $this->container->auditService()->log('page.restore', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.page_restored'));
        $this->container->appRedirect()->to(route('admin.pages.index') . '?status=deleted');
    }





}
