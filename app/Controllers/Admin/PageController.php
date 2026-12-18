<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Db;
use App\Models\HlebRequestAdapter;
use App\Models\MenuItem;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\PostSlug;
use App\Services\Admin\PostFormService;
use App\Services\Auth\AuthService;
use App\Services\Content\PostTypes;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: публичные страницы — список, создание, правка, удаление,
 * синхронизация пункта меню и отложенная публикация.
 */
final class PageController extends Controller
{
    use AdminHelpers;

    /** Разбор форм записи: валидация, таксономии, контент. */
    private function forms(): PostFormService
    {
        return new PostFormService(
            new HlebRequestAdapter($this->request()),
            fn (string $key, array $params = []): string => $this->t($key, $params)
        );
    }
    /** Список публичных страниц. */
    public function pagesList(): string
    {
        // Тот же список контента, что у постов и вопросов: тип — параметр.
        $managesAll = Gate::allowsCurrent(PostTypes::capability('page'));
        $userId = (int) (new AuthService())->id();
        $authorId = $managesAll ? null : $userId;
        $sectionIds = $managesAll ? [] : SectionModerators::categoriesOf($userId);
        [$pages] = PostAdminQuery::adminPage('page', '', 'all', 200, 0, $authorId, $sectionIds);

        return $this->adminRender('admin/pages/index', [
            'title' => $this->t('admin.pages_title'),
            'active' => 'pages',
            'pages' => $pages,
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
        ]);
    }





    /** Сохранить новую страницу. */
    public function pageStore(): void
    {
        $this->authorizeCreate('page');

        if (!$this->allowCreateRate('page', '/admin/pages/create')) {
            return;
        }

        $data = $this->forms()->validatePageData();

        $id = Db::transaction(function () use ($data): int {
            $id = Post::createPost(array_merge($data, [
                'type' => 'page',
                'author_id' => (new AuthService())->id(),
            ]));
            $this->forms()->syncPageMenu($id, $data, null);
            PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), (int) (new AuthService())->id());

            return $id;
        });

        Audit::log('page.create', 'post', $id);
        Session::setFlash('admin', $this->t('admin.page_created'));
        Redirect::to('/admin/pages/' . $id . '/edit');
    }





    /** Форма редактирования страницы. */
    public function pageEdit(int $id): string
    {
        $page = PostAdminQuery::findForEdit($id);

        if ($page === null || ($page['type'] ?? '') !== 'page') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($page);

        return $this->adminRender('admin/pages/edit', [
            'title' => $this->t('admin.page_edit_title'),
            'active' => 'pages',
            'page' => $page,
            'in_menu' => MenuItem::findByUrl('/' . (string) $page['slug']) !== null,
            ...$this->contentFormContext($id),
        ]);
    }





    /** Обновить страницу. */
    public function pageUpdate(int $id): void
    {
        $page = PostAdminQuery::findForEdit($id);

        if ($page === null || ($page['type'] ?? '') !== 'page') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($page);

        $data = $this->forms()->validatePageData($id);

        if ($data['content_json'] === null && (string) ($page['content_json'] ?? '') !== '') {
            $data['content_json'] = $page['content_json'];
        }

        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;

        $updated = Db::transaction(function () use ($id, $data, $page, $expectedVersion): bool {
            $oldSlug = (string) $page['slug'];
            if (!Post::updatePost($id, array_merge($data, ['type' => 'page']), $expectedVersion)) {
                return false;
            }
            PostSlug::remember($id, $oldSlug, (string) $data['slug']);
            $this->forms()->syncPageMenu($id, $data, $oldSlug !== $data['slug'] ? $oldSlug : null);
            PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), (int) ($page['author_id'] ?? 0));

            return true;
        });

        if (!$updated) {
            Session::setFlash('admin_error', $this->t('admin.post_version_conflict'));
            Redirect::to('/admin/pages/' . $id . '/edit');

            return;
        }

        Audit::log('page.update', 'post', $id);
        Session::setFlash('admin', $this->t('admin.page_saved'));
        Redirect::to('/admin/pages/' . $id . '/edit');
    }





    /** Удалить страницу (в корзину). */
    public function pageDestroy(int $id): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/pages');
            return;
        }

        $this->authorizeRecordOfType($id, 'page');

        $page = PostAdminQuery::findForEdit($id);
        if ($page !== null) {
            $item = MenuItem::findByUrl('/' . (string) $page['slug']);
            if ($item !== null) {
                MenuItem::delete((int) $item['id']);
            }
        }

        Post::softDelete($id);
        Audit::log('page.delete', 'post', $id);
        Session::setFlash('admin', $this->t('admin.page_deleted'));
        Redirect::to('/admin/pages');
    }





}
