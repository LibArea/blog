<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\Db;
use App\Services\Auth\AuthService;
use App\Services\Security\SessionPolicy;

/**
 * Учёт просмотров записей: итог в posts.views и разбивка по дням
 * в post_views_daily.
 *
 * Один посетитель — один просмотр записи в сутки (cookie mts_seen).
 * Боты и авторизованные пользователи не считаются: иначе редактор,
 * обновляющий страницу, накручивал бы счётчик.
 */
final class PostViews
{
    private const COOKIE = 'mts_seen';

    /** Сколько id записей помним в cookie за текущие сутки. */
    private const MAX_SEEN = 100;

    private const BOT_PATTERN = '/bot|crawl|spider|slurp|yandex|google|bing|ahrefs|semrush|facebookexternalhit|telegram|vkshare|twitterbot|applebot|duckduckbot|baiduspider|petalbot|curl\/|wget\/|python-requests|go-http-client|headless|monitoring/i';

    /** Засчитать просмотр записи (GET, анонимно, не бот, раз в сутки). true — если засчитан. */
    public static function record(int $postId): bool
    {
        if ($postId < 1 || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return false;
        }

        $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '' || preg_match(self::BOT_PATTERN, $ua) === 1) {
            return false;
        }

        try {
            if ((new AuthService())->check()) {
                return false;
            }
        } catch (\Throwable) {
            // Вне HTTP-запроса (юнит-тесты без контейнера) просто продолжаем.
        }

        $today = date('Y-m-d');
        $seen = self::seenToday($today);
        if (isset($seen[$postId])) {
            return false;
        }

        try {
            Db::run(
                'INSERT INTO `post_views_daily` (`post_id`, `day`, `views`) VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE `views` = `views` + 1',
                [$postId, $today]
            );
            Db::run('UPDATE `posts` SET `views` = `views` + 1 WHERE `id` = ?', [$postId]);
        } catch (\Throwable) {
            // Таблица ещё не мигрирована или БД недоступна — выдачу не ломаем.
            return false;
        }

        $seen[$postId] = true;
        $ids = array_slice(array_keys($seen), -self::MAX_SEEN);
        self::setCookie($today . '|' . implode('.', $ids));

        return true;
    }

    /** @return array<int, true> id записей, просмотренных сегодня */
    private static function seenToday(string $today): array
    {
        $raw = (string) ($_COOKIE[self::COOKIE] ?? '');
        if ($raw === '') {
            return [];
        }

        $parts = explode('|', $raw, 2);
        if (count($parts) !== 2 || $parts[0] !== $today) {
            return [];
        }

        $seen = [];
        foreach (explode('.', $parts[1]) as $id) {
            if (ctype_digit($id) && (int) $id > 0) {
                $seen[(int) $id] = true;
            }
        }

        return $seen;
    }

    private static function setCookie(string $value): void
    {
        $secure = false;
        try {
            $secure = SessionPolicy::isSecureRequest($_SERVER);
        } catch (\Throwable) {
        }

        if (!headers_sent()) {
            setcookie(self::COOKIE, $value, [
                'expires' => strtotime('tomorrow'),
                'path' => '/',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        $_COOKIE[self::COOKIE] = $value;
    }
}
