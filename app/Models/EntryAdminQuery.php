<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;
use App\Services\Pagination\PageRows;

/**
 * Админские выборки записей: списки, счётчики, корзина, отложенные публикации.
 */
final class EntryAdminQuery
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Запись по id без ограничений по статусу — для админки.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->run(
            'SELECT ' . EntrySelect::COLUMNS_AUTHOR_COVER . ' ' . EntrySelect::JOINS_AUTHOR_COVER . '
             WHERE p.`id` = ? AND p.`deleted_at` IS NULL
             LIMIT 1',
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Тип записи по id, включая записи в корзине; null — записи нет. */
    public function typeOf(int $id): ?string
    {
        $type = $this->db->run("SELECT `type` FROM `entries` WHERE `id` = ? LIMIT 1", [$id])->fetchColumn();

        return is_string($type) && $type !== '' ? $type : null;
    }

    /** Тип активной (не в корзине) записи по id; null — записи нет. */
    public function typeOfActive(int $id): ?string
    {
        $type = $this->db->run(
            "SELECT `type` FROM `entries` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1",
            [$id]
        )->fetchColumn();

        return is_string($type) && $type !== '' ? $type : null;
    }

    /** Тип и id записи по id (для поиска владельца); null — записи нет. */
    public function authorIdOf(int $id): int
    {
        $authorId = $this->db->run(
            "SELECT `author_id` FROM `entries` WHERE `id` = ? AND `type` = 'question' LIMIT 1",
            [$id]
        )->fetchColumn();

        return (int) $authorId;
    }

    /** Хеш пароля записи по id (пусто, если не задан или записи нет). */
    public function passwordHash(int $id): string
    {
        $hash = $this->db->run("SELECT `password_hash` FROM `entries` WHERE `id` = ? LIMIT 1", [$id])->fetchColumn();

        return is_string($hash) ? $hash : '';
    }

    /**
     * Поля записи для индексатора (IndexNow): slug, тип, статус, видимость и даты.
     *
     * @return array<string, mixed>|null
     */
    public function indexRow(int $id): ?array
    {
        $row = $this->db->run(
            'SELECT `slug`, `type`, `status`, `visibility`, `published_at`, `deleted_at` FROM `entries` WHERE `id` = ? LIMIT 1',
            [$id]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /** Сколько вопросов ждёт модерации в админке. */
    /**
     * Количество неудалённых записей и страниц по языкам.
     *
     * @return array<string, array{posts:int, pages:int, total:int}>
     */
    public function activeCountsByLocale(): array
    {
        $rows = $this->db->run(
            "SELECT `locale`,
                    COALESCE(SUM(`type` = 'post'), 0) AS `entries`,
                    COALESCE(SUM(`type` = 'page'), 0) AS `pages`,
                    COUNT(*) AS `total`
             FROM `entries`
             WHERE `deleted_at` IS NULL
             GROUP BY `locale`"
        )->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            $locale = (string) ($row['locale'] ?? '');
            if ($locale !== '') {
                $result[$locale] = [
                    'posts' => (int) ($row['posts'] ?? 0),
                    'pages' => (int) ($row['pages'] ?? 0),
                    'total' => (int) ($row['total'] ?? 0),
                ];
            }
        }

        return $result;
    }

    public function countPendingQuestions(): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `entries` WHERE `type` = 'question' AND `status` = 'pending' AND `deleted_at` IS NULL"
        )->fetchColumn();
    }

    /** Пост для редактирования в админке (включая неопубликованные).
     * @return array<string, mixed>|null */
    public function findForEdit(int $id): ?array
    {
        $row = $this->db->run(
            'SELECT ' . EntrySelect::COLUMNS_COVER . ' ' . EntrySelect::JOINS_COVER . '
             WHERE p.`id` = ? AND p.`deleted_at` IS NULL LIMIT 1',
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Все переводы одной группы записей (для блока «Переводы» в форме).
     *
     * @return array<int, array<string, mixed>>
     */
    public function translationsForGroup(string $group, string $type): array
    {
        if (trim($group) === '') {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            "SELECT `id`, `locale`, `title`, `slug`, `status`, `published_at`
             FROM `entries`
             WHERE `translation_group` = ? AND `type` = ? AND `deleted_at` IS NULL
             ORDER BY `locale` ASC, `id` ASC",
            [$group, $type]
        )->fetchAll();

        return $rows;
    }

    /**
     * Перевод записи той же группы на указанный язык.
     *
     * @return array<string, mixed>|null
     */
    public function translationInGroup(string $group, string $type, string $locale): ?array
    {
        if (trim($group) === '') {
            return null;
        }

        $row = $this->db->run(
            "SELECT `id`, `locale`, `title`, `slug`, `status`
             FROM `entries`
             WHERE `translation_group` = ? AND `type` = ? AND `locale` = ? AND `deleted_at` IS NULL
             ORDER BY `id` ASC LIMIT 1",
            [$group, $type, $locale]
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Id всех записей той же группы переводов, включая текущую.
     *
     * @param array<string, mixed> $entry
     * @return list<int>
     */
    public function translationGroupIds(array $entry): array
    {
        $id = (int) ($entry['id'] ?? 0);
        if ($id < 1) {
            return [];
        }

        $type = (string) ($entry['type'] ?? '');
        $group = trim((string) ($entry['translation_group'] ?? ''));
        if ($group === '' || $type === '') {
            return [$id];
        }

        $rows = $this->db->run(
            "SELECT `id` FROM `entries`
             WHERE `deleted_at` IS NULL AND `type` = ?
               AND (`id` = ? OR (`translation_group` = ? AND `translation_group` <> ''))",
            [$type, $id, $group]
        )->fetchAll();

        $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['id'], (array) $rows)));
        if (!in_array($id, $ids, true)) {
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * Ближайшие отложенные публикации (по дате), для блока на дашборде.
     *
     * @return array<int, array<string, mixed>>
     */
    public function scheduledUpcoming(int $days = 7, int $limit = 10, ?int $authorId = null): array
    {
        $days = max(1, min(60, $days));
        $limit = max(1, min(50, $limit));

        $sql = "SELECT `id`, `type`, `title`, `slug`, `published_at`
             FROM `entries`
             WHERE `status` = 'published' AND `deleted_at` IS NULL
               AND `published_at` IS NOT NULL AND `published_at` > NOW()
               AND `published_at` <= DATE_ADD(NOW(), INTERVAL ? DAY)";
        $params = [$days];

        if ($authorId !== null) {
            $sql .= ' AND (`author_id` = ? OR EXISTS (SELECT 1 FROM `entry_authors` pa
                        WHERE pa.`entry_id` = `entries`.`id` AND pa.`user_id` = ?))';
            $params[] = $authorId;
            $params[] = $authorId;
        }

        $sql .= ' ORDER BY `published_at` ASC, `id` ASC LIMIT ?';
        $params[] = $limit;

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * Короткий список записей и страниц для выпадающих списков в админке.
     *
     * @return array<int, array<string, mixed>>
     */
    public function titlesForSelect(int $limit = 100, ?int $authorId = null): array
    {
        $sql = "SELECT `id`, `title`, `type`, `status`
             FROM `entries`
             WHERE `deleted_at` IS NULL";
        $params = [];

        if ($authorId !== null) {
            $sql .= ' AND `author_id` = ?';
            $params[] = $authorId;
        }

        $sql .= ' ORDER BY `updated_at` DESC, `id` DESC LIMIT ?';
        $params[] = max(1, min(300, $limit));

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run($sql, $params)->fetchAll();

        return $rows;
    }

    /**
         * Список постов админки вместе с общим числом под фильтром — одним запросом.
         *
         * total берётся из того же результата через COUNT(*) OVER (), поэтому список
         * и счётчик не могут разойтись.
         *
         * @param list<int> $sectionIds разделы, где пользователь — модератор
         * @return array{0: array<int, array<string, mixed>>, 1: int}
         */
    public function adminPage(string $type = 'post', string $query = '', string $status = 'all', int $limit = 50, int $offset = 0, ?int $authorId = null, array $sectionIds = [], ?string $locale = null, bool $missingTranslation = false): array
    {
        [$where, $params] = self::adminWhere($type, $query, $status, $authorId, $sectionIds, $locale, $missingTranslation);

        $rows = $this->db->run(
            'SELECT ' . EntrySelect::COLUMNS_AUTHOR_COVER . ',
                    COUNT(*) OVER () AS `total` '
            . EntrySelect::JOINS_AUTHOR_COVER
            . ' ' . $where . '
             ORDER BY p.`created_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?',
            array_merge($params, [$limit, $offset])
        )->fetchAll();

        [$entries, $total] = PageRows::split((array) $rows);

        // Пустая страница за пределами выдачи: COUNT(*) OVER () не с чем вернуть.
        if ($entries === [] && $offset > 0) {
            $total = (int) $this->db->run(
                "SELECT COUNT(*) FROM `entries` p $where",
                $params
            )->fetchColumn();
        }

        return [$entries, $total];
    }

    /** Счётчики по статусам — для вкладок списка.
     * @param list<int> $sectionIds разделы, где пользователь — модератор
     * @return array<string, int> */
    public function adminCounts(string $type = 'post', ?int $authorId = null, array $sectionIds = [], ?string $locale = null, bool $missingTranslation = false): array
    {
        $sql = "SELECT COUNT(*) AS `all`,
                    COALESCE(SUM(p.`status` = 'draft'), 0) AS `draft`,
                    COALESCE(SUM(p.`status` = 'pending'), 0) AS `pending`,
                    COALESCE(SUM(p.`status` = 'published' AND (p.`published_at` IS NULL OR p.`published_at` <= NOW())), 0) AS `published`,
                    COALESCE(SUM(p.`status` = 'published' AND p.`published_at` > NOW()), 0) AS `scheduled`
             FROM `entries` p
             WHERE p.`type` = ? AND p.`deleted_at` IS NULL";
        $params = [$type];
        [$scopeSql, $scopeParams] = self::authorScope('p', $authorId, $sectionIds);
        $sql .= $scopeSql;
        $params = array_merge($params, $scopeParams);
        if (\App\Services\I18n\Locales::isProvided($locale)) {
            $sql .= ' AND p.`locale` = ?';
            $params[] = (string) $locale;
        }
        [$missingSql, $missingParams] = self::missingTranslationCondition('p', $locale, $type, $missingTranslation);
        $sql .= $missingSql;
        $params = array_merge($params, $missingParams);
        $row = $this->db->run($sql, $params)->fetch();

        return [
            'all' => (int) ($row['all'] ?? 0),
            'published' => (int) ($row['published'] ?? 0),
            'scheduled' => (int) ($row['scheduled'] ?? 0),
            'draft' => (int) ($row['draft'] ?? 0),
            'pending' => (int) ($row['pending'] ?? 0),
            'deleted' => $this->countTrashed($type, $authorId, $sectionIds, $locale, $missingTranslation),
        ];
    }

    /**
     * @param list<int> $sectionIds разделы, где пользователь — модератор
     * @return array{0:string,1:array<int, int|string>}
     */
    private static function adminWhere(string $type, string $query, string $status, ?int $authorId = null, array $sectionIds = [], ?string $locale = null, bool $missingTranslation = false): array
    {
        $where = 'WHERE p.`type` = ?' . ($status === 'deleted' ? ' AND p.`deleted_at` IS NOT NULL' : ' AND p.`deleted_at` IS NULL');
        $params = [$type];

        [$scopeSql, $scopeParams] = self::authorScope('p', $authorId, $sectionIds);
        $where .= $scopeSql;
        $params = array_merge($params, $scopeParams);

        if (\App\Services\I18n\Locales::isProvided($locale)) {
            $where .= ' AND p.`locale` = ?';
            $params[] = (string) $locale;
        }
        [$missingSql, $missingParams] = self::missingTranslationCondition('p', $locale, $type, $missingTranslation);
        $where .= $missingSql;
        $params = array_merge($params, $missingParams);

        if ($status === 'pending') {
            $where .= ' AND p.`status` = ?';
            $params[] = 'pending';
        } elseif ($status === 'scheduled') {
            $where .= ' AND p.`status` = ? AND p.`published_at` IS NOT NULL AND p.`published_at` > NOW()';
            $params[] = 'published';
        } elseif ($status === 'published') {
            $where .= ' AND p.`status` = ? AND (p.`published_at` IS NULL OR p.`published_at` <= NOW())';
            $params[] = 'published';
        } elseif ($status === 'draft') {
            $where .= ' AND p.`status` = ?';
            $params[] = 'draft';
        }

        $query = trim($query);
        if ($query !== '') {
            $like = '%' . $query . '%';
            $where .= ' AND (p.`title` LIKE ? OR p.`excerpt` LIKE ? OR p.`slug` LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        return [$where, $params];
    }

    /**
     * Фильтр по автору с учётом разделов, где пользователь — модератор.
     *
     * @param list<int> $sectionIds
     * @return array{0:string,1:list<int>}
     */
    private static function authorScope(string $alias, ?int $authorId, array $sectionIds): array
    {
        if ($authorId === null) {
            return ['', []];
        }

        $sql = " AND ({$alias}.`author_id` = ? OR EXISTS (SELECT 1 FROM `entry_authors` pa WHERE pa.`entry_id` = {$alias}.`id` AND pa.`user_id` = ?)";
        $params = [$authorId, $authorId];

        $sectionIds = array_values(array_unique(array_filter(
            array_map('intval', $sectionIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($sectionIds !== []) {
            $placeholders = implode(',', array_fill(0, count($sectionIds), '?'));
            $sql .= " OR EXISTS (SELECT 1 FROM `term_relationships` tr
                        JOIN `taxonomies` t ON t.`id` = tr.`taxonomy_id`
                        WHERE tr.`entry_id` = {$alias}.`id`
                          AND t.`taxonomy` = 'category'
                          AND t.`id` IN ({$placeholders}))";
            $params = array_merge($params, $sectionIds);
        }

        return [$sql . ')', $params];
    }

    /**
     * Корзина: записи с deleted_at, с автором и обложкой.
     *
     * @param list<int> $sectionIds разделы, где пользователь — модератор
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function trashedPage(int $limit = 100, int $offset = 0, ?int $authorId = null, string $type = 'post', array $sectionIds = [], ?string $locale = null, bool $missingTranslation = false): array
    {
        $where = 'WHERE p.`deleted_at` IS NOT NULL AND p.`type` = ?';
        $params = [$type];
        [$scopeSql, $scopeParams] = self::authorScope('p', $authorId, $sectionIds);
        $where .= $scopeSql;
        $params = array_merge($params, $scopeParams);
        if (\App\Services\I18n\Locales::isProvided($locale)) {
            $where .= ' AND p.`locale` = ?';
            $params[] = (string) $locale;
        }
        [$missingSql, $missingParams] = self::missingTranslationCondition('p', $locale, $type, $missingTranslation);
        $where .= $missingSql;
        $params = array_merge($params, $missingParams);
        $rows = $this->db->run(
            'SELECT ' . EntrySelect::COLUMNS_AUTHOR . ',
                    COUNT(*) OVER () AS `total` '
            . EntrySelect::JOINS_AUTHOR
            . ' ' . $where . '
             ORDER BY p.`deleted_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?',
            array_merge($params, [$limit, $offset])
        )->fetchAll();

        [$entries, $total] = PageRows::split((array) $rows);

        if ($entries === [] && $offset > 0) {
            $total = $this->countTrashed($type, $authorId, $sectionIds, $locale, $missingTranslation);
        }

        return [$entries, $total];
    }

    /** @param list<int> $sectionIds разделы, где пользователь — модератор */
    public function countTrashed(string $type = 'post', ?int $authorId = null, array $sectionIds = [], ?string $locale = null, bool $missingTranslation = false): int
    {
        $sql = 'SELECT COUNT(*) FROM `entries` p WHERE p.`deleted_at` IS NOT NULL AND p.`type` = ?';
        $params = [$type];
        [$scopeSql, $scopeParams] = self::authorScope('p', $authorId, $sectionIds);
        $sql .= $scopeSql;
        $params = array_merge($params, $scopeParams);
        if (\App\Services\I18n\Locales::isProvided($locale)) {
            $sql .= ' AND p.`locale` = ?';
            $params[] = (string) $locale;
        }
        [$missingSql, $missingParams] = self::missingTranslationCondition('p', $locale, $type, $missingTranslation);
        $sql .= $missingSql;
        $params = array_merge($params, $missingParams);

        return (int) $this->db->run($sql, $params)->fetchColumn();
    }

    /**
     * Языки записей, в которых уже есть перевод для каждой группы из списка.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, list<string>>
     */
    public function translationLocalesByGroup(array $rows, string $type): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $group = trim((string) ($row['translation_group'] ?? ''));
            if ($group !== '') {
                $groups[$group] = $group;
            }
        }
        if ($groups === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($groups), '?'));
        $rows = $this->db->run(
            "SELECT DISTINCT `translation_group`, `locale`
             FROM `entries`
             WHERE `deleted_at` IS NULL AND `type` = ? AND `translation_group` IN ({$placeholders})",
            array_merge([$type], array_values($groups))
        )->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            $group = (string) ($row['translation_group'] ?? '');
            $locale = (string) ($row['locale'] ?? '');
            if ($group !== '' && $locale !== '') {
                $result[$group][] = $locale;
            }
        }

        return $result;
    }

    /**
     * Условие «нет перевода ни на один другой включённый язык».
     *
     * @return array{0:string,1:list<string>}
     */
    private static function missingTranslationCondition(string $alias, ?string $locale, string $type, bool $enabled): array
    {
        if (!$enabled) {
            return ['', []];
        }

        $current = \App\Services\I18n\Locales::isProvided($locale)
            ? (string) $locale
            : \App\Services\I18n\ContentI18n::defaultLocale();
        $others = array_values(array_filter(
            \App\Services\I18n\ContentI18n::contentLocales(),
            static fn (string $code): bool => $code !== $current
        ));
        if ($others === []) {
            return ['', []];
        }

        $placeholders = implode(',', array_fill(0, count($others), '?'));
        $sql = " AND ({$alias}.`translation_group` IS NULL OR {$alias}.`translation_group` = '' OR NOT EXISTS (
                    SELECT 1 FROM `entries` mt
                    WHERE mt.`deleted_at` IS NULL
                      AND mt.`type` = ?
                      AND mt.`translation_group` = {$alias}.`translation_group`
                      AND mt.`locale` IN ({$placeholders})
                ))";

        return [$sql, array_merge([$type], $others)];
    }

    /** Тип и автор записи, включая корзину: для проверки прав. */
    /** @return array{id:int,type:string,author_id:int}|null */
    public function accessRow(int $id): ?array
    {
        $row = $this->db->run('SELECT `id`, `type`, `author_id` FROM `entries` WHERE `id` = ? LIMIT 1', [$id])->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'type' => (string) $row['type'],
            'author_id' => (int) $row['author_id'],
        ];
    }

    /**
     * Заблокировать строку поста для обновления (SELECT ... FOR UPDATE).
     *
     * @return array<string, mixed>|null
     */
    public function lockRow(int $id): ?array
    {
        $row = $this->db->run('SELECT `type`, `deleted_at` FROM `entries` WHERE `id` = ? FOR UPDATE', [$id])->fetch();

        return $row === false ? null : (array) $row;
    }

    /** Заблокировать версию поста (SELECT `version` ... FOR UPDATE). */
    public function lockVersion(int $id): int
    {
        $version = $this->db->run('SELECT `version` FROM `entries` WHERE `id` = ? FOR UPDATE', [$id])->fetchColumn();

        return (int) $version;
    }

    /** Перевести вопрос в черновик (отклонение). */
    public function setQuestionStatusDraft(int $id): void
    {
        $this->db->run(
            "UPDATE `entries` SET `status` = 'draft', `updated_at` = NOW(), `version` = `version` + 1
             WHERE `id` = ? AND `type` = 'question'",
            [$id]
        );
    }

    /** Удалить вопрос из корзины (без восстановления). */
    public function deleteQuestionTrashed(int $id): void
    {
        $this->db->run(
            "DELETE FROM `entries` WHERE `id` = ? AND `type` = 'question' AND `deleted_at` IS NOT NULL",
            [$id]
        );
    }

    /** Установить обложку поста. */
    public function setCover(int $postId, int $mediaId): void
    {
        $this->db->run(
            "UPDATE `entries` SET `cover_id` = ?, `updated_at` = NOW(), `version` = `version` + 1 WHERE `id` = ?",
            [$mediaId, $postId]
        );
    }
}
