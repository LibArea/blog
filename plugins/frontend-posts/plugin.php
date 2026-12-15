<?php

declare(strict_types=1);

namespace Plugins\FrontendPosts;

use App\Models\PostAuthor;
use App\Services\Auth\AuthService;
use App\Services\Content\ContentAccess;
use App\Services\Content\PostTypes;
use App\Services\Hooks\Hooks;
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
