<?php

declare(strict_types=1);

namespace Plugins\FrontendPosts;

use App\Models\PostAuthor;
use App\Services\Auth\AuthService;
use App\Services\Content\ContentAccess;
use App\Services\Content\PostTypes;
use App\Services\Hooks\Hooks;
use App\Services\I18n\TranslatorService;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Security\Gate;

/**
 * Плагин «Публикация с фронта».
 *
 * Вся логика находится в маршрутах и контроллере PublishController:
 * ядро не требует изменений, собственных таблиц нет.
 */
final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        $this->addFilter(Hooks::FILTER_POST_NEW_URL, $this->newPostUrl(...));
        $this->addFilter(Hooks::FILTER_POST_EDIT_URL, $this->postEditUrl(...));
        $this->addFilter(Hooks::FILTER_NAV_ITEMS, $this->navItems(...));
        $this->addAction(Hooks::POST_CARD_AFTER, $this->cardEditLink(...));
    }

    /**
     * Кнопка «Новая запись» в шапке сайта ведёт в редактор плагина.
     * Пустая строка скрывает кнопку, если у пользователя нет прав на публикацию.
     */
    public function newPostUrl(mixed $url): string
    {
        $auth = new AuthService();
        $user = $auth->user();
        if ($user === null) {
            return '';
        }

        $id = (int) ($user['id'] ?? 0);
        if ($id > 0 && (Gate::allows($id, 'content.create', $user) || Gate::allows($id, 'content.edit', $user))) {
            return '/publish';
        }

        return is_string($url) ? $url : '';
    }

    /**
     * Пункт «Написать» в публичном меню для тех, кто может публиковать записи.
     * Не дублирует уже существующий пункт /publish.
     */
    public function navItems(mixed $items): array
    {
        $list = is_array($items) ? array_values($items) : [];
        $auth = new AuthService();
        $user = $auth->user();
        if ($user === null) {
            return $list;
        }

        $id = (int) ($user['id'] ?? 0);
        if ($id < 1 || !(Gate::allows($id, 'content.create', $user) || Gate::allows($id, 'content.edit', $user))) {
            return $list;
        }

        foreach ($list as $item) {
            if (is_array($item) && (string) ($item['url'] ?? '') === '/publish') {
                return $list;
            }
        }

        $list[] = [
            'label' => TranslatorService::instance()->t('plugin.frontend-posts.nav_write'),
            'url' => '/publish',
            'target' => '_self',
        ];

        return $list;
    }

    /**
     * Ссылка «Редактировать» в карточке записи для авторов и редакторов.
     *
     * @param mixed $post
     */
    public function cardEditLink(mixed $post): void
    {
        $url = $this->postEditUrl('', $post);
        if ($url === '' || !str_starts_with($url, '/publish/edit/')) {
            return;
        }

        $label = TranslatorService::instance()->t('plugin.frontend-posts.edit');
        echo '<a class="fp-card-edit" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
    }

    /**
     * Ссылка «Редактировать» на странице полной записи ведёт в редактор плагина,
     * если у пользователя есть право редактировать именно эту запись.
     * Иначе возвращается исходный адрес (обычно админка).
     */
    public function postEditUrl(mixed $url, mixed $post = null): string
    {
        $fallback = is_string($url) ? $url : '';
        if (!is_array($post)) {
            return $fallback;
        }

        $postId = (int) ($post['id'] ?? 0);
        if ($postId < 1 || (string) ($post['type'] ?? 'post') !== 'post') {
            return $fallback;
        }

        $auth = new AuthService();
        $user = $auth->user();
        if ($user === null) {
            return $fallback;
        }

        $userId = (int) ($user['id'] ?? 0);
        $canManage = $userId > 0 && ContentAccess::canManage(
            $post,
            $userId,
            Gate::allows($userId, PostTypes::capability('post'), $user),
            Gate::allows($userId, 'content.create', $user),
            PostAuthor::isCoAuthor($postId, $userId)
        );

        return $canManage ? '/publish/edit/' . $postId : $fallback;
    }
}
