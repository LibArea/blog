<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Пункты меню сайта, выводимые в шапке темы.
 *
 * Используется таблица `menu_items` исходной схемы: меню `main` — шапка сайта.
 * Если пунктов нет, темы показывают свой стандартный набор ссылок.
 */
final class MenuItem
{
    private const TABLE = 'menu_items';

    private const COLUMNS = '`id`, `menu`, `label`, `url`, `target`, `sort_order`, `is_active`, `created_at`, `updated_at`';

    public const MENU = 'main';

    /**
     * Все пункты главного меню по порядку.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        $rows = Db::run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `menu` = ?
             ORDER BY `sort_order` ASC, `id` ASC",
            [self::MENU]
        )->fetchAll();

        return $rows;
    }

    /**
     * Все пункты (любого меню) в исходном порядке — для экспорта контента.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::run("SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` ORDER BY `id` ASC")->fetchAll();

        return $rows;
    }

    /**
     * Только активные пункты — для вывода в шапке.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function visible(): array
    {
        $rows = Db::run(
            "SELECT `id`, `label`, `url`, `target` FROM `" . self::TABLE . "`
             WHERE `menu` = ? AND `is_active` = 1
             ORDER BY `sort_order` ASC, `id` ASC",
            [self::MENU]
        )->fetchAll();

        return $rows;
    }

    /**
     * Пункт меню по адресу — для синхронизации со страницами.
     *
     * @return array<string, mixed>|null
     */
    public static function findByUrl(string $url): ?array
    {
        $row = Db::run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `menu` = ? AND `url` = ? LIMIT 1",
            [self::MENU, $url]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }
    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $row = Db::run("SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    public static function count(): int
    {
        return (int) Db::run(
            "SELECT COUNT(*) AS c FROM `" . self::TABLE . "` WHERE `menu` = ?",
            [self::MENU]
        )->fetch()['c'];
    }

    /** Добавить пункт в конец списка. */
    public static function create(string $label, string $url, bool $active = true): int
    {
        $next = (int) Db::run(
            "SELECT COALESCE(MAX(`sort_order`), 0) + 1 AS n FROM `" . self::TABLE . "` WHERE `menu` = ?",
            [self::MENU]
        )->fetch()['n'];

        Db::run(
            "INSERT INTO `" . self::TABLE . "` (`menu`, `label`, `url`, `sort_order`, `is_active`)
             VALUES (?, ?, ?, ?, ?)",
            [self::MENU, $label, $url, $next, $active ? 1 : 0]
        );

        return Db::lastId();
    }

    /**
     * Создать пункт при импорте контента: menu и даты из архива. Возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public static function importCreate(array $data): int
    {
        Db::run(
            "INSERT INTO `" . self::TABLE . "` (`menu`, `label`, `url`, `target`, `sort_order`, `is_active`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [
                $data['menu'] ?? self::MENU,
                $data['label'],
                $data['url'] ?? '/',
                $data['target'] ?? '',
                $data['sort_order'] ?? 0,
                $data['is_active'] ?? 1,
            ]
        );

        return Db::lastId();
    }

    public static function update(int $id, string $label, string $url, bool $active): void
    {
        Db::run(
            "UPDATE `" . self::TABLE . "` SET `label` = ?, `url` = ?, `is_active` = ? WHERE `id` = ?",
            [$label, $url, $active ? 1 : 0, $id]
        );
    }

    public static function delete(int $id): void
    {
        Db::run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [$id]);
    }

    /** Передвинуть пункт на одну позицию вверх (-1) или вниз (+1). */
    public static function move(int $id, int $direction): void
    {
        $items = self::all();
        $index = null;

        foreach ($items as $i => $item) {
            if ((int) $item['id'] === $id) {
                $index = (int) $i;
                break;
            }
        }

        if ($index === null) {
            return;
        }

        $swapWith = $direction < 0 ? $index - 1 : $index + 1;
        if (!isset($items[$swapWith])) {
            return;
        }

        $current = (int) $items[$index]['id'];
        $other = (int) $items[$swapWith]['id'];

        // Нумеруем заново и меняем два соседних местами.
        foreach ($items as $position => $item) {
            $sort = (int) $position + 1;
            $itemId = (int) $item['id'];

            if ($itemId === $current) {
                $sort = $swapWith + 1;
            } elseif ($itemId === $other) {
                $sort = $index + 1;
            }

            Db::run(
                "UPDATE `" . self::TABLE . "` SET `sort_order` = ? WHERE `id` = ?",
                [$sort, $itemId]
            );
        }
    }

    /**
     * Безопасный адрес для вывода в шаблоне: только относительные пути и http(s).
     */
    public static function safeUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            return '/';
        }

        if (preg_match('~^https?://~i', $url) === 1) {
            return $url;
        }

        return '/' . ltrim($url, '/');
    }
}
