<?php

declare(strict_types=1);

namespace Plugins\Karma;

use App\Services\Cache\CacheTags;
use App\Services\Cache\PageCache;
use App\Services\Feed\FeedRegistry;
use App\Services\Hooks\Hooks;
use App\Services\Http\Url;
use App\Services\I18n\TranslatorService;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginAssets;

/**
 * Карма авторов за реакции читателей.
 *
 * Плагин слушает хук ядра `reaction.toggled`, хранит итог в `user_karma`
 * и журнал в `karma_log`, показывает значок в карточках записей, блок
 * в профиле автора и счётчик в шапке, а также добавляет ленту `?sort=karma`.
 */
final class Plugin extends AbstractPlugin
{
    private ?KarmaService $karma = null;

    public function register(): void
    {
        $this->addAction(Hooks::REACTION_TOGGLED, $this->onReactionToggled(...));
        $this->addAction(Hooks::HEAD_END, $this->styles(...));
        $this->addAction(Hooks::ENTRY_CARD_AFTER, $this->cardBadge(...));
        $this->addAction(Hooks::AUTHOR_PROFILE_CARD, $this->profileBadge(...));
        $this->addAction(Hooks::HEADER_ACTIONS, $this->headerBadge(...));

        if ($this->services()->feedRegistry()->get(KarmaFeed::ID) === null) {
            $this->services()->feedRegistry()->register(new KarmaFeed($this->services()->entryQuery()));
        }
    }

    /** Начислить или списать карму после переключения реакции. */
    public function onReactionToggled(
        string $type,
        int $targetId,
        string $kind,
        bool $active,
        ?int $userId,
        string $actorKey,
        string $action,
        ?string $previousKind = null
    ): void {
        $settings = $this->settings();
        $result = $this->karma()->apply(
            $type,
            $targetId,
            $kind,
            $active,
            $userId,
            $actorKey,
            $action,
            $previousKind,
            max(1, (int) $settings->get('weight', 1))
        );

        if ($result !== null) {
            PageCache::forgetTags([CacheTags::author((int) $result['user_id'])]);
        }
    }

    /** Значок кармы автора в карточке записи. */
    public function cardBadge(mixed $post): void
    {
        if (!is_array($post) || !$this->setting('show_card')) {
            return;
        }

        $authorId = (int) ($post['author_id'] ?? 0);
        if ($authorId < 1) {
            return;
        }

        $score = self::formatScore($this->karma()->scoreFor($authorId));
        $title = $this->t('badge_title', ['score' => $score]);

        echo '<span class="karma-badge" title="' . self::e($title) . '">★ ' . self::e($score) . '</span>';
    }

    /** Блок кармы в профиле автора. */
    public function profileBadge(mixed $author): void
    {
        if (!is_array($author) || !$this->setting('show_profile')) {
            return;
        }

        $authorId = (int) ($author['id'] ?? 0);
        if ($authorId < 1) {
            return;
        }

        $score = self::formatScore($this->karma()->scoreFor($authorId));

        echo '<div class="karma-profile">'
            . '<span class="karma-profile__label">' . self::e($this->t('profile_label')) . '</span>'
            . '<strong class="karma-profile__score">' . self::e($score) . '</strong>'
            . '</div>';
    }

    /** Счётчик кармы текущего пользователя в шапке. */
    public function headerBadge(): void
    {
        if (!$this->setting('show_header')) {
            return;
        }

        $user = $this->services()->auth()->user();
        if ($user === null) {
            return;
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1) {
            return;
        }

        $score = self::formatScore($this->karma()->scoreFor($userId));
        $title = $this->t('header_title', ['score' => $score]);
        $username = (string) ($user['username'] ?? '');

        echo '<a class="karma-header" href="' . self::e(Url::author($username)) . '" title="' . self::e($title) . '">'
        . '★ ' . self::e($score) . '</a>';
    }

    /** Подключение стилей плагина из его assets. */
    public function styles(): void
    {
        $slug = $this->slug();
        if ($slug === '') {
            return;
        }

        $url = PluginAssets::url($slug, 'karma.css', $this->meta);
        if ($url !== '') {
            echo '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        }
    }

    private function karma(): KarmaService
    {
        return $this->karma ??= new KarmaService();
    }

    private function setting(string $name): bool
    {
        return (bool) $this->settings()->get($name, true);
    }

    /** @param array<string, scalar> $params */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t('plugin.karma.' . $key, $params);
    }

    private static function formatScore(int $score): string
    {
        return $score > 0 ? '+' . $score : (string) $score;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
