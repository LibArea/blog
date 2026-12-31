<?php

declare(strict_types=1);

namespace Plugins\Bookmarks;

use App\Services\Auth\AuthService;
use App\Services\Hooks\Hooks;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginAssets;
use App\Services\Plugins\PluginText;
use App\Services\Security\Csrf;
use Hleb\Static\Session;

/**
 * Плагин «Закладки»: личный список сохранённых записей.
 *
 * Кнопка выводится на карточках записей и на странице записи (только
 * вошедшим читателям), список — в личном кабинете, в меню пользователя и
 * на отдельной странице /bookmarks. Хранение — таблица user_bookmarks,
 * создаётся миграцией плагина.
 */
final class Plugin extends AbstractPlugin
{
    private const FLASH = 'bookmarks_flash';

    private const FLASH_KEYS = [
        'added' => 'plugin.bookmarks.flash_added',
        'removed' => 'plugin.bookmarks.flash_removed',
        'error_csrf' => 'plugin.bookmarks.error_csrf',
        'error_not_found' => 'plugin.bookmarks.error_not_found',
    ];

    /** @var array<int, true>|null Кэш закладок текущего читателя на запрос. */
    private ?array $bookmarkedIds = null;

    public function register(): void
    {
        $this->addAction(Hooks::HEAD_END, $this->assets(...));
        $this->addAction(Hooks::ENTRY_CARD_AFTER, $this->cardButton(...));
        $this->addAction(Hooks::ENTRY_ACTIONS, $this->contentButton(...));
        $this->addAction(Hooks::AUTH_ACCOUNT_SECTIONS, $this->accountSection(...));
        $this->addFilter(Hooks::FILTER_USER_MENU_ITEMS, $this->userMenuItems(...));
        $this->addAction(Hooks::ENTRY_DELETED, $this->forgetPost(...));
    }

    /** Стили и скрипт плагина. */
    public function assets(): void
    {
        $slug = $this->slug();
        if ($slug === '') {
            return;
        }

        $css = PluginAssets::url($slug, 'bookmarks.css', $this->meta);
        if ($css !== '') {
            echo '<link rel="stylesheet" href="' . htmlspecialchars($css, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        }

        $js = PluginAssets::url($slug, 'bookmarks.js', $this->meta);
        if ($js !== '') {
            echo '<script src="' . htmlspecialchars($js, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" defer></script>';
        }
    }

    /** Кнопка на карточке записи в списках. */
    public function cardButton(mixed $post): void
    {
        $this->button($post, 'card');
    }

    /** Компактная кнопка на строке реакций под записью. */
    public function contentButton(mixed $post): void
    {
        $this->button($post, 'content');
    }

    private function button(mixed $post, string $place): void
    {
        if (!is_array($post)) {
            return;
        }

        $postId = (int) ($post['id'] ?? 0);
        if ($postId < 1) {
            return;
        }

        // Кнопка только для обычных записей блога и только опубликованных.
        if ((string) ($post['type'] ?? 'post') !== 'post') {
            return;
        }
        $status = (string) ($post['status'] ?? '');
        if ($status !== '' && $status !== 'published') {
            return;
        }

        // Закладки личные — гостям кнопку не показываем (и кэш гостевых страниц не зависит от неё).
        $userId = AuthService::currentId();
        if ($userId === null || $userId < 1) {
            return;
        }

        echo $this->services()->viewFinder()->render('@plugin-bookmarks/button', [
            'post_id' => $postId,
            'bookmarked' => isset($this->ids($userId)[$postId]),
            'compact' => true,
            'csrf' => Csrf::token(),
            'action_url' => route('plugin.bookmarks.toggle', ['post_id' => $postId], 'post'),
        ]);
    }

    /**
     * Секция «Мои закладки» в личном кабинете.
     *
     * @param mixed $user
     */
    public function accountSection(mixed $user): void
    {
        if (!is_array($user)) {
            return;
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1) {
            return;
        }

        try {
            [$items, $total] = $this->bookmarkService()->page($userId, $user, 5, 0);
        } catch (\Throwable) {
            return;
        }

        echo $this->services()->viewFinder()->render('@plugin-bookmarks/account', [
            'items' => $items,
            'total' => $total,
            'csrf' => Csrf::token(),
            'message' => $this->flashMessage(),
            'all_url' => route('plugin.bookmarks.index'),
        ]);
    }

    /**
     * Пункт «Мои закладки» в меню пользователя.
     *
     * @param mixed $items
     * @param mixed $user
     * @return array<int, mixed>
     */
    public function userMenuItems(mixed $items, mixed $user = null): array
    {
        $list = is_array($items) ? array_values($items) : [];
        if (!is_array($user) || (int) ($user['id'] ?? 0) < 1) {
            return $list;
        }

        $list[] = [
            'label' => PluginText::translate($this->slug(), 'plugin.bookmarks.menu'),
            'url' => route('plugin.bookmarks.index'),
            'icon' => 'bookmark',
        ];

        return $list;
    }

    /** Удалённая запись не должна оставаться в закладках. */
    public function forgetPost(mixed $postId): void
    {
        $id = (int) $postId;
        if ($id < 1) {
            return;
        }

        try {
            $this->bookmarkService()->deleteForPost($id);
        } catch (\Throwable) {
            // Таблица ещё не создана или БД недоступна — запись просто не попадёт в список.
        }
    }

    /** @return array<int, true> */
    private function ids(int $userId): array
    {
        if ($this->bookmarkedIds === null) {
            try {
                $this->bookmarkedIds = $this->bookmarkService()->idsForUser($userId);
            } catch (\Throwable) {
                $this->bookmarkedIds = [];
            }
        }

        return $this->bookmarkedIds;
    }

    private function bookmarkService(): BookmarkService
    {
        return new BookmarkService(
            $this->services()->feedVisibility(),
            $this->services()->feedQuery(),
            $this->services()->entryContent(),
        );
    }

    private function flashMessage(): ?string
    {
        $flash = Session::getFlash(self::FLASH);
        if (!is_string($flash) || $flash === '' || !isset(self::FLASH_KEYS[$flash])) {
            return null;
        }

        return PluginText::translate($this->slug(), self::FLASH_KEYS[$flash]);
    }
}
