<?php

declare(strict_types=1);

namespace Plugins\Karma;

use App\Services\Auth\AuthService;
use App\Services\Cache\CacheTags;
use App\Services\Cache\PageCache;
use App\Services\Feed\FeedRegistry;
use App\Services\Hooks\Hooks;
use App\Services\Http\Url;
use App\Services\I18n\TranslatorService;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginSettings;
use App\Services\Security\Csp;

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
        $this->addAction(Hooks::POST_CARD_AFTER, $this->cardBadge(...));
        $this->addAction(Hooks::AUTHOR_PROFILE_CARD, $this->profileBadge(...));
        $this->addAction(Hooks::HEADER_ACTIONS, $this->headerBadge(...));

        if (FeedRegistry::get(KarmaFeed::ID) === null) {
            FeedRegistry::register(new KarmaFeed());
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
        $settings = PluginSettings::for($this->slug());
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

        $user = (new AuthService())->user();
        if ($user === null) {
            return;
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1) {
            return;
        }

        $score = self::formatScore($this->karma()->scoreFor($userId));
        $title = $this->t('header_title', ['score' => $score]);

            echo '<a class="karma-header" href="' . self::e(Url::author((int) $userId)) . '" title="' . self::e($title) . '">'
            . '★ ' . self::e($score) . '</a>';
    }

    /** Стили блока; nonce обязателен из-за CSP. */
    public function styles(): void
    {
        $nonce = self::e(Csp::nonce());

        echo '<style nonce="' . $nonce . '">'
            . '.karma-badge{display:inline-flex;align-items:center;gap:3px;margin-left:8px;padding:1px 7px;'
            . 'border:1px solid var(--m-border,#e5e0d8);border-radius:999px;font-size:12px;line-height:1.6;'
            . 'color:var(--m-muted,#8a847a);white-space:nowrap}'
            . '.karma-profile{display:inline-flex;align-items:baseline;gap:8px;margin:0;padding:10px 14px;'
            . 'border:1px solid var(--m-border,#e5e0d8);border-radius:8px;white-space:nowrap}'
            . '.karma-profile__label{font-size:13px;color:var(--m-muted,#8a847a);text-transform:uppercase;'
            . 'letter-spacing:.05em}'
            . '.karma-profile__score{font-size:18px;font-weight:700}'
            . '.karma-header{display:inline-flex;align-items:center;gap:3px;padding:2px 8px;'
            . 'border:1px solid currentColor;border-radius:999px;font-size:12px;line-height:1.5;'
            . 'text-decoration:none;color:inherit;opacity:.85}'
            . '.karma-header:hover{opacity:1}'
            . '</style>';
    }

    private function karma(): KarmaService
    {
        return $this->karma ??= new KarmaService();
    }

    private function setting(string $name): bool
    {
        return (bool) PluginSettings::for($this->slug())->get($name, true);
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

    private function slug(): string
    {
        return (string) ($this->meta()['slug'] ?? 'karma');
    }
}
