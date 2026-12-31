<?php

declare(strict_types=1);

namespace Plugins\Feeds;

use App\Models\Db;
use App\Services\Auth\AuthService;
use App\Services\Feed\FeedRegistry;
use App\Services\Feed\FeedVisibility;
use App\Services\Feed\ViewerAwareFeed;
use App\Services\Hooks\Hooks;
use App\Services\Http\Url;
use App\Services\I18n\TranslatorService;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginAssets;
use App\Services\Plugins\PluginText;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Settings\BlogMode;

/**
 * Подписки на авторов и ленты «Моя лента» / «Популярное».
 *
 * Ядро уже даёт личные блоги авторов, публикацию в категориях, права ролей,
 * реакции и счёт просмотров. Плагин добавляет только соцслой: подписку на
 * автора, персональную ленту подписок и ленту популярных записей.
 */
final class Plugin extends AbstractPlugin
{
    /** Ключ flash-сообщения о подписке. */
    private const FLASH = 'feeds_subscribe';

    /** Коды flash → ключи перевода. */
    private const FLASH_KEYS = [
        'ok.subscribed' => 'plugin.feeds.ok_subscribed',
        'ok.unsubscribed' => 'plugin.feeds.ok_unsubscribed',
        'error.csrf' => 'plugin.feeds.error_csrf',
        'error.self' => 'plugin.feeds.error_self',
        'error.disabled' => 'plugin.feeds.error_disabled',
    ];

    public function register(): void
    {
        $this->addAction(Hooks::HEAD_END, $this->styles(...));

        $settings = $this->settings();

        // Регистрируем альтернативные ленты: "Моя лента" и "Популярное".
        if ($settings->get('my_feed_enabled', true)) {
            if ($this->services()->feedRegistry()->get(MyFeed::ID) === null) {
                $this->services()->feedRegistry()->register(new MyFeed($this->services()->feedVisibility(), $this->services()->feedQuery()));
            }
            $this->addFilter(Hooks::FILTER_FEED_DEFAULT, $this->defaultFeed(...));
        }
        if ($settings->get('popular_enabled', true) && $this->services()->feedRegistry()->get(PopularFeed::ID) === null) {
            $this->services()->feedRegistry()->register(new PopularFeed($this->services()->feedVisibility(), $this->services()->feedQuery()));
        }

        // Показываем вкладки лент ("Моя лента / Свежее / Популярное")
        // на главной странице — на любой теме, через общий хук.
        $this->addAction(Hooks::LISTING_HEADER_AFTER, $this->feedTabs(...));

        // Пустое состояние «Моей ленты»: подсказка и авторы для подписки.
        $this->addAction(Hooks::LISTING_EMPTY, $this->emptyFeed(...));

        // Личные страницы автора в выпадающем меню пользователя.
        $this->addFilter(Hooks::FILTER_USER_MENU_ITEMS, $this->userMenuItems(...));

        // Список активных подписок в личном кабинете.
        $this->addAction(Hooks::AUTH_ACCOUNT_SECTIONS, $this->accountSubscriptions(...));
    }

    /** Подключение стилей плагина из его assets. */
    public function styles(): void
    {
        $slug = $this->slug();
        if ($slug === '') {
            return;
        }

        $url = PluginAssets::url($slug, 'feeds.css', $this->meta);
        if ($url !== '') {
            echo '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        }
        $js = PluginAssets::url($slug, 'feed-settings.js', $this->meta);
        if ($js !== '') {
            echo '<script src="' . htmlspecialchars($js, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" defer></script>';
        }
    }

    /**
     * Секция активных подписок в личном кабинете.
     *
     * @param mixed $user
     */
    public function accountSubscriptions(mixed $user): void
    {
        if (!BlogMode::isCollective() || !is_array($user)) {
            return;
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1) {
            return;
        }

        $message = null;
        $flash = \Hleb\Static\Session::getFlash(self::FLASH);
        if (is_string($flash) && $flash !== '' && isset(self::FLASH_KEYS[$flash])) {
            $message = PluginText::translate('feeds', self::FLASH_KEYS[$flash]);
        }

        echo $this->services()->viewFinder()->render('@plugin-feeds/account-subscriptions', [
            'authors' => (new SubscriptionService($this->services()->subscription()))->subscribedAuthors($userId),
            'csrf' => Csrf::token(),
            'message' => $message,
        ]);
    }

    /**
     * Пункты «Мои записи» и «Статистика» в меню пользователя.
     *
     * @param mixed $items
     * @param mixed $user
     * @return array<int, mixed>
     */
    public function userMenuItems(mixed $items, mixed $user = null): array
    {
        $list = is_array($items) ? array_values($items) : [];
        if (!is_array($user)) {
            return $list;
        }

        $id = (int) ($user['id'] ?? 0);
        if ($id < 1 || !($this->services()->gate()->allows($id, 'content.create', $user) || $this->services()->gate()->allows($id, 'content.edit', $user))) {
            return $list;
        }

        $list[] = [
            'label' => PluginText::translate('feeds', 'plugin.feeds.menu_my_posts'),
            'url' => route('plugin.feeds.posts'),
            'icon' => 'edit',
        ];
        $list[] = [
            'label' => PluginText::translate('feeds', 'plugin.feeds.menu_stats'),
            'url' => route('plugin.feeds.stats'),
            'icon' => 'chart',
        ];

        return $list;
    }

    /** Для вошедшего читателя главная по умолчанию открывает «Мою ленту». */
    public function defaultFeed(mixed $default, mixed $viewer = null): string
    {
        $id = is_string($default) && $default !== '' ? $default : FeedRegistry::DEFAULT;
        if (!is_array($viewer) || (int) ($viewer['id'] ?? 0) < 1) {
            return $id;
        }

        return $this->services()->feedRegistry()->get(MyFeed::ID) !== null ? MyFeed::ID : $id;
    }

    /**
     * Вкладки лент на главной.
     *
     * Хук вызывается в index.twig всех тем только для главной
     * (context.type = home). Ядро само рисует вкладки лишь в теме default;
     * здесь мы выводим их из плагина, чтобы работало на любой теме.
     */
    public function feedTabs(mixed $context): void
    {
        if (!is_array($context) || ($context['type'] ?? '') !== 'home') {
            return;
        }

        // Активная лента приходит в контексте хука (default — 'latest').
        $active = (string) ($context['feed'] ?? 'latest');

        $viewer = $this->services()->feedVisibility()->viewer();
        $feeds = [];
        foreach ($this->services()->feedRegistry()->all() as $id => $feed) {
            if ($feed instanceof ViewerAwareFeed && !$feed->isAvailableFor($viewer)) {
                continue;
            }
            $feeds[$id] = $this->feedLabel($feed->label());
        }

        $userId = AuthService::currentId();
        $showSettings = BlogMode::isCollective()
            && $userId !== null
            && $userId > 0
            && $this->services()->feedRegistry()->get(MyFeed::ID) !== null;
        if (count($feeds) < 2 && !$showSettings) {
            return;
        }

        $base = Url::content('/');

        echo $this->services()->viewFinder()->render('@plugin-feeds/feeds', [
            'feeds' => $feeds,
            'active_feed' => $active !== '' ? $active : 'latest',
            'base_url' => $base,
            'show_settings' => $showSettings,
            'authors_url' => $showSettings ? route('plugin.feeds.authors') : '',
            'csrf' => $showSettings ? Csrf::token() : '',
        ]);
    }

    /**
     * Пустое состояние «Моей ленты» на главной.
     *
     * @param mixed $context
     */
    public function emptyFeed(mixed $context): void
    {
        if (!is_array($context) || ($context['type'] ?? '') !== 'home' || ($context['feed'] ?? 'latest') !== MyFeed::ID) {
            return;
        }

        $auth = $this->services()->auth();
        $user = $auth->check() ? $auth->user() : null;
        $userId = is_array($user) ? (int) ($user['id'] ?? 0) : 0;

        echo $this->services()->viewFinder()->render('@plugin-feeds/my-feed-empty', [
            'guest' => $userId < 1,
            'authors' => $userId > 0 && BlogMode::isCollective() ? $this->suggestedAuthors($userId) : [],
            'csrf' => Csrf::token(),
            'login_url' => Url::content('/login'),
            'latest_url' => Url::content('/') . '?sort=latest',
        ]);
    }

    /**
     * Авторы с опубликованными записями, на которых можно подписаться.
     *
     * @return list<array{id:int,username:string,posts_count:int,avatar_path:?string}>
     */
    private function suggestedAuthors(int $userId, int $limit = 5): array
    {
        if (!BlogMode::isCollective()) {
            return [];
        }

        try {
            [$typeSql, $typeParams] = \App\Services\Content\EntryTypes::feedSql('p');
            $rows = Db::run(
                "SELECT u.`id`, u.`username`, av.`path` AS `avatar_path`, COUNT(p.`id`) AS `posts_count`
                 FROM `users` u
                 JOIN `entries` p ON p.`author_id` = u.`id`
                 LEFT JOIN `media` av ON av.`id` = u.`avatar_id`
                 WHERE " . $typeSql . " AND p.`status` = 'published'
                   AND p.`visibility` = 'public'
                   AND p.`deleted_at` IS NULL
                   AND (p.`published_at` IS NULL OR p.`published_at` <= NOW())
                   AND u.`id` <> ? AND u.`deleted_at` IS NULL AND u.`is_active` = 1
                   AND NOT EXISTS (
                       SELECT 1 FROM `subscriptions` s
                       WHERE s.`user_id` = ?
                         AND s.`target_type` = 'author'
                         AND s.`target_id` = u.`id`
                   )
                 GROUP BY u.`id`, u.`username`, av.`path`
                 ORDER BY MAX(p.`published_at`) DESC, u.`id` DESC
                 LIMIT ?",
                [...$typeParams, $userId, $userId, max(1, min(10, $limit))]
            )->fetchAll();
        } catch (\Throwable) {
            return [];
        }

        $authors = [];
        foreach ((array) $rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $username = trim((string) ($row['username'] ?? ''));
            if ($id > 0 && $username !== '') {
                $avatarPath = trim((string) ($row['avatar_path'] ?? ''));
                $authors[] = [
                    'id' => $id,
                    'username' => $username,
                    'posts_count' => (int) ($row['posts_count'] ?? 0),
                    'avatar_path' => $avatarPath !== '' ? $avatarPath : null,
                ];
            }
        }

        return $authors;
    }

    /**
     * Перевести метку ленты.
     *
     * Ключи плагина (`plugin.*`) переводим через PluginText, ключи ядра
     * (например `feed.latest`) и готовый текст — через TranslatorService::t,
     * который не трогает строки без распознаваемого ключа.
     */
    private function feedLabel(string $label): string
    {
        return str_starts_with($label, 'plugin.')
            ? PluginText::translate('feeds', $label)
            : TranslatorService::instance()->t($label);
    }

}
