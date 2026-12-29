<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Пункты меню сайта, выводимые в шапке темы.
 *
 * Используется таблица `menu_items` исходной схемы: меню `main` — шапка сайта.
 * Если пунктов нет, темы показывают свой стандартный набор ссылок.
 */
final class MenuItem
{
    private const TABLE = 'menu_items';

    private const COLUMNS = '`id`, `menu`, `label`, `url`, `target`, `entry_group`, `sort_order`, `is_active`, `created_at`, `updated_at`';

    public const MENU = 'main';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Все пункты главного меню по порядку.
     *
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `menu` = ?
             ORDER BY `sort_order` ASC, `id` ASC",
            [self::MENU]
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Все пункты (любого меню) в исходном порядке — для экспорта контента.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run("SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` ORDER BY `id` ASC")->fetchAll();

        return $rows;
    }

    /**
     * Только активные пункты — для вывода в шапке.
     *
     * @return array<int, array<string, mixed>>
     */
    public function visible(): array
    {
        $rows = $this->db->run(
            "SELECT `id`, `label`, `url`, `target` FROM `" . self::TABLE . "`
             WHERE `menu` = ? AND `is_active` = 1
             ORDER BY `sort_order` ASC, `id` ASC",
            [self::MENU]
        )->fetchAll();

        return (array) $rows;
    }

    /**
     * Пункт меню по адресу — для синхронизации со страницами.
     *
     * @return array<string, mixed>|null
     */
    public function findByUrl(string $url): ?array
    {
        $row = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `menu` = ? AND `url` = ? LIMIT 1",
            [self::MENU, $url]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Управляемый пункт меню, привязанный к группе переводов страницы.
     *
     * @return array<string, mixed>|null
     */
    public function findByGroup(string $group): ?array
    {
        $group = trim($group);
        if ($group === '') {
            return null;
        }

        $row = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "`
             WHERE `menu` = ? AND `entry_group` = ? ORDER BY `id` ASC LIMIT 1",
            [self::MENU, $group]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->run("SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "` WHERE `id` = ? LIMIT 1", [$id])->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    public function count(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) AS c FROM `" . self::TABLE . "` WHERE `menu` = ?",
            [self::MENU]
        )->fetch()['c'];
    }

    /** Добавить пункт в конец списка. */
    public function create(string $label, string $url, bool $active = true, ?string $entryGroup = null): int
    {
        $next = (int) $this->db->run(
            "SELECT COALESCE(MAX(`sort_order`), 0) + 1 AS n FROM `" . self::TABLE . "` WHERE `menu` = ?",
            [self::MENU]
        )->fetch()['n'];

        $entryGroup = $entryGroup !== null ? trim($entryGroup) : null;

        $this->db->run(
            "INSERT INTO `" . self::TABLE . "` (`menu`, `label`, `url`, `entry_group`, `sort_order`, `is_active`)
             VALUES (?, ?, ?, ?, ?, ?)",
            [self::MENU, $label, $url, $entryGroup === '' ? null : $entryGroup, $next, $active ? 1 : 0]
        );

        return $this->db->lastId();
    }

    /**
     * Создать пункт при импорте контента: menu и даты из архива. Возвращает id.
     *
     * @param array<string, mixed> $data
     */
    public function importCreate(array $data): int
    {
        $entryGroup = trim((string) ($data['entry_group'] ?? ''));

        $this->db->run(
            "INSERT INTO `" . self::TABLE . "` (`menu`, `label`, `url`, `target`, `entry_group`, `sort_order`, `is_active`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [
                $data['menu'] ?? self::MENU,
                $data['label'],
                $data['url'] ?? '/',
                $data['target'] ?? '',
                $entryGroup !== '' ? $entryGroup : null,
                $data['sort_order'] ?? 0,
                $data['is_active'] ?? 1,
            ]
        );

        return $this->db->lastId();
    }

    public function update(int $id, string $label, string $url, bool $active): void
    {
        $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `label` = ?, `url` = ?, `is_active` = ? WHERE `id` = ?",
            [$label, $url, $active ? 1 : 0, $id]
        );
    }

    public function delete(int $id): void
    {
        $this->db->run("DELETE FROM `" . self::TABLE . "` WHERE `id` = ?", [$id]);
    }

    /** Передвинуть пункт на одну позицию вверх (-1) или вниз (+1). */
    public function move(int $id, int $direction): void
    {
        $items = $this->all();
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

            $this->db->run(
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
