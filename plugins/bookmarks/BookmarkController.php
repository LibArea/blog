<?php

declare(strict_types=1);

namespace Plugins\Bookmarks;

use App\Models\Db;
use App\Services\Content\EntryTypes;
use App\Services\Feed\FeedVisibility;
use App\Services\I18n\TranslatorService;
use App\Services\Plugins\PluginController;
use App\Services\Plugins\PluginText;
use Hleb\Http404NotFoundException;
use Hleb\Static\Session;

/**
 * Закладки «Читать позже»: страница списка и переключение закладки.
 *
 *   GET  /bookmarks                 — страница закладок (только для вошедших)
 *   POST /bookmarks/toggle/{post_id} — добавить/убрать запись
 *
 * При AJAX-запросе toggle возвращает JSON, обычная форма — редирект
 * с flash-сообщением обратно на запись, в кабинет или на страницу закладок.
 */
final class BookmarkController extends PluginController
{
    private const FLASH = 'bookmarks_flash';

    private const FLASH_KEYS = [
        'added' => 'plugin.bookmarks.flash_added',
        'removed' => 'plugin.bookmarks.flash_removed',
        'error_csrf' => 'plugin.bookmarks.error_csrf',
        'error_not_found' => 'plugin.bookmarks.error_not_found',
    ];

    protected function pluginSlug(): string
    {
        return 'bookmarks';
    }

    /** Страница «Читать позже». */
    public function index(): string
    {
        $user = $this->currentUser();
        if ($user === null) {
            return $this->renderPage('index', [
                'guest' => true,
                'title' => PluginText::translate('bookmarks', 'plugin.bookmarks.guest_title'),
                'heading' => PluginText::translate('bookmarks', 'plugin.bookmarks.guest_title'),
                'intro' => PluginText::translate('bookmarks', 'plugin.bookmarks.guest_text'),
                'seo' => [
                    'title' => PluginText::translate('bookmarks', 'plugin.bookmarks.guest_title'),
                    'description' => '',
                    'robots' => 'noindex, nofollow',
                ],
            ]);
        }

        $userId = (int) ($user['id'] ?? 0);
        $limit = 20;
        $page = max(1, (int) ($this->request()->get('page')?->asPositiveInt() ?? 1));

        $service = $this->bookmarkService();
        [$items, $total] = $service->page($userId, $user, $limit, ($page - 1) * $limit);
        $pages = max(1, (int) ceil($total / $limit));
        if ($page > $pages) {
            $page = $pages;
            [$items, $total] = $service->page($userId, $user, $limit, ($page - 1) * $limit);
        }

        return $this->renderPage('index', [
            'guest' => false,
            'title' => PluginText::translate('bookmarks', 'plugin.bookmarks.title'),
            'heading' => PluginText::translate('bookmarks', 'plugin.bookmarks.title'),
            'intro' => PluginText::translate('bookmarks', 'plugin.bookmarks.intro'),
            'items' => $items,
            'pager' => ['page' => $page, 'pages' => $pages, 'total' => $total],
            'message' => $this->flashMessage(),
            'seo' => [
                'title' => PluginText::translate('bookmarks', 'plugin.bookmarks.title'),
                'description' => PluginText::translate('bookmarks', 'plugin.bookmarks.intro'),
                'robots' => 'noindex, nofollow',
            ],
        ]);
    }

    /** POST /bookmarks/toggle/{post_id} — добавить или убрать закладку. */
    public function toggle(): string
    {
        $postId = $this->routeParamInt('post_id');
        if ($postId < 1) {
            throw new Http404NotFoundException(TranslatorService::instance()->t('error.404.title'));
        }

        $user = $this->currentUser();
        if ($user === null) {
            if ($this->isAjax()) {
                return $this->json(['ok' => false, 'error' => 'auth'], 401);
            }
            $user = $this->requireUser();
        }

        if (!$this->validCsrf()) {
            if ($this->isAjax()) {
                return $this->json(['ok' => false, 'error' => 'csrf'], 400);
            }
            $this->flash(self::FLASH, 'error_csrf');
            $this->redirect($this->backUrl($postId, $this->returnTarget()));

            return '';
        }

        $post = $this->findBookmarkable($postId, $user);
        if ($post === null) {
            if ($this->isAjax()) {
                return $this->json(['ok' => false, 'error' => 'not_found'], 404);
            }
            $this->flash(self::FLASH, 'error_not_found');
            $this->redirect(route('plugin.bookmarks.index'));

            return '';
        }

        $userId = (int) ($user['id'] ?? 0);
        $bookmarked = $this->bookmarkService()->toggle($userId, $postId);

        if ($this->isAjax()) {
            return $this->json(['ok' => true, 'bookmarked' => $bookmarked]);
        }

        $this->flash(self::FLASH, $bookmarked ? 'added' : 'removed');
        $this->redirect($this->backUrl($postId, $this->returnTarget(), $post));

        return '';
    }

    /**
     * Опубликованная доступная пользователю запись (тип post) или null.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    private function findBookmarkable(int $postId, array $user): ?array
    {
        $condition = $this->container->feedVisibility()->condition($user, FeedVisibility::SCOPE_FEED);
        $row = Db::run(
            "SELECT p.`id`, p.`type`, p.`slug` FROM `entries` p
             WHERE p.`id` = ? AND p.`type` = 'post' AND " . $condition['sql'] . ' LIMIT 1',
            [$postId, ...$condition['params']]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /** Куда вернуть после обычной формы: post | bookmarks | account. */
    private function returnTarget(): string
    {
        $return = trim((string) $this->request()->post('return')->asString());

        return in_array($return, ['post', 'bookmarks', 'account'], true) ? $return : 'post';
    }

    private function bookmarkService(): BookmarkService
    {
        return new BookmarkService(
            $this->container->feedVisibility(),
            $this->container->feedQuery(),
            $this->container->entryContent(),
        );
    }

    /**
     * @param array<string, mixed>|null $post
     */
    private function backUrl(int $postId, string $target, ?array $post = null): string
    {
        if ($target === 'account') {
            return route('account.index');
        }
        if ($target === 'bookmarks') {
            return route('plugin.bookmarks.index');
        }

        if ($post === null) {
            $row = Db::run(
                "SELECT `type`, `slug` FROM `entries` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1",
                [$postId]
            )->fetch();
            $post = is_array($row) ? $row : null;
        }

        $type = (string) ($post['type'] ?? 'post');
        $slug = trim((string) ($post['slug'] ?? ''));

        return $slug !== '' ? EntryTypes::url($type, $slug) : '/';
    }

    private function flashMessage(): ?string
    {
        $flash = Session::getFlash(self::FLASH);
        if (!is_string($flash) || $flash === '' || !isset(self::FLASH_KEYS[$flash])) {
            return null;
        }

        return PluginText::translate('bookmarks', self::FLASH_KEYS[$flash]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function renderPage(string $template, array $params = []): string
    {
        return $this->renderPlugin($template, array_merge([
            'guest' => false,
            'title' => '',
            'heading' => '',
            'intro' => '',
            'items' => [],
            'pager' => ['page' => 1, 'pages' => 1, 'total' => 0],
            'message' => null,
            'csrf' => $this->csrfToken(),
            'list_url' => route('plugin.bookmarks.index'),
            'seo' => ['title' => '', 'description' => '', 'robots' => 'noindex, nofollow'],
        ], $params));
    }
}
