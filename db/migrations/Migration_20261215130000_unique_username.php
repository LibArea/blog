<?php

declare(strict_types=1);

use Phphleb\Migration\Src\StandardMigration;

/**
 * Логин уникален: на него ссылается публичный адрес автора.
 *
 * Перед добавлением индекса пустые логины заменяются на «user-{id}»,
 * а дубликаты (все, кроме первого по id) получают суффикс «-{id}».
 * Обнаружение дубликатов и проверка занятости имён идут средствами MySQL
 * (учитывается коллация utf8mb4_unicode_ci), а длина имени — в символах
 * (многобайтовые имена): суффикс резервируется до обрезки основы.
 */
final class Migration_20261215130000_unique_username extends StandardMigration
{
    /** Длина столбца `username` (символы). */
    private const MAX_LENGTH = 100;

    public function up(\PDO $db): void
    {
        // На чистой установке все up() сначала вызываются для сбора SQL, а
        // выполняются уже потом: таблицы `users` на этот момент ещё нет — её
        // создаёт предыдущая миграция схемы. Дубликатов в новой таблице тоже
        // нет, поэтому сразу планируем уникальный индекс.
        if (!$this->hasTable($db, 'users')) {
            $this->addSql('ALTER TABLE `users` ADD UNIQUE KEY `username` (`username`)');

            return;
        }

        $rows = $db->query('SELECT `id`, `username` FROM `users` ORDER BY `id` ASC')->fetchAll(\PDO::FETCH_ASSOC);

        // Кого переименовываем: пустые логины и дубликаты (кроме первого по id).
        // Дубликаты ищет MySQL с учётом коллации столбца (регистр, диакритика).
        $rename = [];
        foreach ($rows as $row) {
            if (trim((string) ($row['username'] ?? '')) === '') {
                $rename[(int) $row['id']] = true;
            }
        }

        $duplicates = $db->query(
            'SELECT `id` FROM (
                SELECT `id`, ROW_NUMBER() OVER (PARTITION BY `username` ORDER BY `id`) AS `rn`
                  FROM `users`
                 WHERE `username` IS NOT NULL AND TRIM(`username`) <> \'\'
            ) ranked
            WHERE ranked.`rn` > 1'
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($duplicates as $dupId) {
            $rename[(int) $dupId] = true;
        }

        if ($rename === []) {
            $this->addSql('ALTER TABLE `users` ADD UNIQUE KEY `username` (`username`)');

            return;
        }

        $conflict = $db->prepare('SELECT `id` FROM `users` WHERE `username` = ? AND `id` <> ?');

        $updates = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (!isset($rename[$id])) {
                continue;
            }
            $base = trim((string) ($row['username'] ?? ''));
            if ($base === '') {
                $base = 'user';
            }
            $updates[$id] = $this->generateCandidate($conflict, $base, $id, $rename);
        }

        foreach ($updates as $id => $newName) {
            $this->addSql("UPDATE `users` SET `username` = " . $db->quote($newName) . " WHERE `id` = " . (int) $id);
        }

        $this->addSql('ALTER TABLE `users` ADD UNIQUE KEY `username` (`username`)');
    }

    public function down(): void
    {
        $this->addSql('ALTER TABLE `users` DROP INDEX `username`');
    }

    /**
     * Подбирает свободное имя: основа (не длиннее MAX_LENGTH минус суффикс)
     * плюс «-{id}». Если вариант уже занят или занят под другим id — пробует
     * «-{id}-{попытка}». Занятость чужими именами проверяет MySQL с учётом
     * коллации; имена переименовываемых строк конфликтом не считаются — они
     * всё равно изменятся.
     *
     * @param array<int, true> $rename
     */
    private function generateCandidate(\PDOStatement $conflict, string $base, int $id, array $rename): string
    {
        for ($attempt = 1; $attempt <= 50; $attempt++) {
            $suffix = '-' . $id;
            if ($attempt > 1) {
                $suffix .= '-' . $attempt;
            }
            $maxBase = self::MAX_LENGTH - mb_strlen($suffix, 'UTF-8');
            if ($maxBase < 1) {
                $maxBase = 1;
            }
            $candidate = mb_substr($base, 0, $maxBase, 'UTF-8') . $suffix;

            $conflict->execute([$candidate, $id]);
            $taken = false;
            foreach ($conflict->fetchAll(\PDO::FETCH_COLUMN) as $ownerId) {
                if (!isset($rename[(int) $ownerId])) {
                    $taken = true;
                    break;
                }
            }
            if (!$taken) {
                return $candidate;
            }
        }

        throw new \RuntimeException('Не удалось подобрать уникальный логин для пользователя #' . $id);
    }

    private function hasTable(\PDO $db, string $table): bool
    {
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?"
        );
        $statement->execute([$table]);

        return (int) $statement->fetchColumn() > 0;
    }
}
