<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Database;
use App\Contracts\SettingsRepository;

/**
 * Репозиторий настроек поверх таблицы `settings`.
 *
 * Зависит от контракта Database и не знает о Hleb; кэш живёт на время
 * жизни экземпляра (в контейнере — на время запроса).
 */
final class DbSettingsRepository implements SettingsRepository
{
    private const TABLE = 'settings';

    /** @var array<string, string>|null */
    private ?array $cache = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, string> */
    public function all(): array
    {
        if ($this->cache === null) {
            $rows = (array) $this->db->run(
                "SELECT `setting_key`, `setting_value` FROM `" . self::TABLE . "`"
            )->fetchAll();

            $this->cache = [];
            foreach ($rows as $row) {
                $key = (string) ($row['setting_key'] ?? '');
                if ($key !== '') {
                    $this->cache[$key] = (string) ($row['setting_value'] ?? '');
                }
            }
        }

        return $this->cache;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();

        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public function set(string $key, string $value): void
    {
        $this->db->run(
            "INSERT INTO `" . self::TABLE . "` (`setting_key`, `setting_value`)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)",
            [$key, $value]
        );
        $this->cache = null;
    }

    /** @param array<string, scalar> $values */
    public function setMany(array $values): void
    {
        if ($values === []) {
            return;
        }

        foreach ($values as $key => $value) {
            $this->db->run(
                "INSERT INTO `" . self::TABLE . "` (`setting_key`, `setting_value`)
                 VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)",
                [(string) $key, (string) $value]
            );
        }
        $this->cache = null;
    }

    public function removePrefix(string $prefix): int
    {
        $statement = $this->db->run(
            'DELETE FROM `' . self::TABLE . "` WHERE `setting_key` LIKE ?",
            [$prefix . '%']
        );

        $this->clearCache();

        return $statement->rowCount();
    }

    public function clearCache(): void
    {
        $this->cache = null;
    }
}
