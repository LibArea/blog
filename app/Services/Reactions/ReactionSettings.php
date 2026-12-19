<?php

declare(strict_types=1);

namespace App\Services\Reactions;

use App\Models\Reaction;

/**
 * Режим реакций отдельно для постов и комментариев.
 *
 * Значения: `off` — выключено, `likes` — одна кнопка «нравится»,
 * `reactions` — набор эмодзи из настройки `reactions.kinds`.
 *
 * Старые установки хранят галочки `reactions.posts` / `reactions.comments`
 * и общий `reactions.mode` — если новых ключей нет, режим выводится из них.
 */
final class ReactionSettings
{
    public const OFF = 'off';
    public const LIKES = 'likes';
    public const REACTIONS = 'reactions';

    /** Ключ настройки для цели: post|comment. */
    public static function settingKey(string $type): string
    {
        return 'reactions.' . ($type === 'comment' ? 'comments' : 'posts') . '_mode';
    }

    /** Текущий режим цели. */
    public static function mode(string $type): string
    {
        $configured = trim((string) \App\Repositories\SettingsLocator::get()->get(self::settingKey($type), ''));

        if ($configured !== '') {
            return self::normalize($configured);
        }

        return self::resolveLegacy(
            \App\Repositories\SettingsLocator::get()->flag($type === 'comment' ? 'reactions.comments' : 'reactions.posts'),
            (string) \App\Repositories\SettingsLocator::get()->get('reactions.mode', self::LIKES)
        );
    }

    /** Включены ли реакции для цели. */
    public static function enabled(string $type): bool
    {
        return self::mode($type) !== self::OFF;
    }

    /**
     * Разрешённые виды реакций для цели.
     *
     * @return array<int, string>
     */
    public static function kinds(string $type): array
    {
        return self::kindsForMode(self::mode($type), (string) \App\Repositories\SettingsLocator::get()->get('reactions.kinds', 'like'));
    }

    /** Допустимое значение режима. */
    public static function normalize(string $mode): string
    {
        $mode = strtolower(trim($mode));

        return in_array($mode, [self::OFF, self::LIKES, self::REACTIONS], true) ? $mode : self::OFF;
    }

    /** Режим по старым галочке и общему переключателю. */
    public static function resolveLegacy(bool $enabled, string $legacyMode): string
    {
        if (!$enabled) {
            return self::OFF;
        }

        return self::normalize($legacyMode) === self::REACTIONS ? self::REACTIONS : self::LIKES;
    }

    /**
     * Виды реакций для конкретного режима и списка из настроек.
     *
     * @return array<int, string>
     */
    public static function kindsForMode(string $mode, string $configured): array
    {
        if (self::normalize($mode) !== self::REACTIONS) {
            return ['like'];
        }

        $list = array_filter(array_map('trim', explode(',', $configured)));
        $kinds = array_values(array_intersect(Reaction::KINDS, $list));

        return $kinds === [] ? ['like'] : $kinds;
    }
}
