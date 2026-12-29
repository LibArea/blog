<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Bootstrap\BaseContainer;
use App\Models\Entry;
use App\Models\EntryMeta;
use App\Services\Content\EntryAccess;
use App\Services\Content\EntryTypes;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\Locales;
use App\Services\Security\Gate;
use App\Services\Security\RoleRegistry;
use PharData;
use RuntimeException;
use Throwable;

/**
 * Импорт архива, собранного ContentExport.
 *
 * Это перенос контента, а не восстановление сайта: пароли и секреты в экспорт
 * не попадают, поэтому пользователи создаются с недоступным паролем и должны
 * сбросить его через «Забыли пароль». Изображения импортируются только те,
 * чьи файлы уже лежат в public/uploads (их приносит бэкап).
 *
 * Импорт идёт в текущую базу и рассчитан на перенос в чистую установку или
 * добавление контента на другой сайт; повторный импорт создаст дубликаты
 * с суффиксом в слаге.
 */
final class ContentImport
{
    public const FORMAT = 'libarea-blog-export';

    public const MAX_BYTES = 64 * 1024 * 1024;

    public function __construct(private readonly string $root)
    {
    }

    /**
     * @param int $fallbackAuthor автор для записей, чьего автора не нашлось
     * @return array{ok:false,error:string,warnings?:list<string>}|array{
     *   ok:true,posts:int,pages:int,comments:int,users:int,terms:int,media:int,menu:int,skipped:int,warnings:list<string>
     * }
     */
    public function import(string $path, int $fallbackAuthor = 0, ?string $format = null, bool $preserveRoles = false): array
    {
        $data = $this->payload($path, $format);
        if (!isset($data['json'])) {
            return ['ok' => false, 'error' => (string) ($data['error'] ?? 'export.import_bad_file')];
        }

        $json = $data['json'];
        $entries = is_array($json['entries'] ?? $json['posts'] ?? null) ? ($json['entries'] ?? $json['posts']) : [];
        if ($entries === []) {
            return ['ok' => false, 'error' => 'export.import_empty'];
        }

        $warnings = [];

        try {
            $result = BaseContainer::instance()->database()->transaction(function () use ($json, $fallbackAuthor, $preserveRoles, &$warnings): array {
                return $this->importAll($json, $fallbackAuthor, $preserveRoles, $warnings);
            });
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'export.import_failed', 'warnings' => $warnings];
        }

        $omitted = $json['meta']['omitted_settings'] ?? [];
        if (is_array($omitted) && $omitted !== []) {
            $warnings[] = 'export.import_settings_skipped';
        }

        return [
            'ok' => true,
            'posts' => $result['posts'],
            'pages' => $result['pages'],
            'comments' => $result['comments'],
            'users' => $result['users'],
            'terms' => $result['terms'],
            'media' => $result['media'],
            'menu' => $result['menu'],
            'skipped' => $result['skipped'],
            'warnings' => $warnings,
        ];
    }

    /**
     * Импорт разделов архива внутри одной транзакции (шаги 1–7).
     *
     * @param array<string, mixed> $json
     * @param list<string> $warnings
     * @return array{ok:true, posts:int, pages:int, comments:int, users:int, terms:int, media:int, menu:int, skipped:int}
     */
    private function importAll(array $json, int $fallbackAuthor, bool $preserveRoles, array &$warnings): array
    {
        $users = is_array($json['users'] ?? null) ? $json['users'] : [];
        $media = is_array($json['media'] ?? null) ? $json['media'] : [];
        $terms = is_array($json['terms'] ?? null) ? $json['terms'] : [];
        $entries = is_array($json['entries'] ?? $json['posts'] ?? null) ? ($json['entries'] ?? $json['posts']) : [];
        $postMeta = is_array($json['entry_meta'] ?? $json['post_meta'] ?? null) ? ($json['entry_meta'] ?? $json['post_meta']) : [];
        $postAuthors = is_array($json['entry_authors'] ?? $json['post_authors'] ?? null) ? ($json['entry_authors'] ?? $json['post_authors']) : [];
        $links = is_array($json['entry_terms'] ?? $json['post_terms'] ?? null) ? ($json['entry_terms'] ?? $json['post_terms']) : [];
        $comments = is_array($json['comments'] ?? null) ? $json['comments'] : [];
        $menu = is_array($json['menu'] ?? null) ? $json['menu'] : [];

        $skipped = 0;

        // 1. Пользователи: существующих ищем по email, новых создаём без пароля.
        $userMap = $this->importUsers($users, $fallbackAuthor, $preserveRoles, $warnings, $skipped);

        // 2. Медиа: только те записи, чьи файлы есть на диске.
        [$mediaMap, $mediaCount] = $this->importMedia($media, $userMap, $skipped);

        // 3. Термины: переносим по исходным ID с учётом локали и группы переводов.
        $termMap = [];
        $termCount = $this->importTerms($terms, $skipped, $termMap);

        // 4. Записи и страницы.
        [$postMap, $postsCount, $pagesCount] = $this->importPosts($entries, $userMap, $mediaMap, $fallbackAuthor, $warnings, $skipped);

        // 4б. Метаданные и соавторы записей (пересчёт post_id и user_id).
        $this->importPostMeta($postMeta, $postMap);
        $this->importPostAuthors($postAuthors, $postMap, $userMap);

        // 5. Связи записей с категориями и тегами.
        $this->importTermLinks($links, $postMap, $termMap, $warnings);

        // 6. Комментарии: сначала строки, потом родители (id меняются).
        $commentsCount = $this->importComments($comments, $postMap, $userMap, $skipped);

        // 7. Меню.
        $menuCount = $this->importMenu($menu, $skipped);

        return [
            'ok' => true,
            'posts' => $postsCount,
            'pages' => $pagesCount,
            'comments' => $commentsCount,
            'users' => count($userMap),
            'terms' => $termCount,
            'media' => $mediaCount,
            'menu' => $menuCount,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param array<int, mixed> $users
     * @param list<string> $warnings
     * @return array<int, int> карта старый id => новый id
     */
    private function importUsers(array $users, int $fallbackAuthor, bool $preserveRoles, array &$warnings, int &$skipped): array
    {
        $userMap = [];

        foreach ($users as $user) {
            $oldId = (int) ($user['id'] ?? 0);
            $email = trim((string) ($user['email'] ?? ''));
            if ($oldId <= 0 || $email === '') {
                $skipped++;

                continue;
            }

            $existing = \App\Bootstrap\BaseContainer::instance()->userQuery()->findByEmail($email);
            if ($existing !== null) {
                $userMap[$oldId] = (int) $existing['id'];

                continue;
            }

            $username = $this->uniqueUsername((string) ($user['username'] ?? 'user' . $oldId));
            // По умолчанию переносим авторство с минимальными правами; роли
            // из архива применяются лишь по явному выбору и в пределах прав актора.
            $sourceRole = (string) ($user['role'] ?? 'user');
            if ($preserveRoles) {
                $role = $this->importedRole($sourceRole, $fallbackAuthor);
                if ($role !== $sourceRole) {
                    $warnings[] = 'export.import_role_reduced';
                }
            } else {
                $role = 'user';
            }

            $userMap[$oldId] = \App\Bootstrap\BaseContainer::instance()->user()->importCreate([
                'username' => $username,
                'email' => $email,
                'role' => $role,
                'is_active' => (int) ($user['is_active'] ?? 1),
                'show_author_page' => (int) ($user['show_author_page'] ?? 1),
                'notify_replies' => (int) ($user['notify_replies'] ?? 1),
                'notify_activity' => (int) ($user['notify_activity'] ?? 1),
                'created_at' => (string) ($user['created_at'] ?? date('Y-m-d H:i:s')),
            ]);
        }

        return $userMap;
    }

    /**
     * @param array<int, mixed> $media
     * @param array<int, int> $userMap
     * @return array{0: array<int, int>, 1: int} карта старый id => новый id и число новых записей
     */
    private function importMedia(array $media, array $userMap, int &$skipped): array
    {
        $mediaMap = [];
        $mediaCount = 0;

        foreach ($media as $item) {
            $path = trim((string) ($item['path'] ?? ''));
            // В базе путь хранится без ведущего слэша (uploads/...), а к public
            // его нужно приклеить как /uploads/... — иначе файл не находится.
            $file = $this->root . '/public/' . ltrim($path, '/');
            if ($path === '' || !is_file($file)) {
                $skipped++;

                continue;
            }

            // Тот же файл уже в медиатеке — переиспользуем запись,
            // иначе повторный импорт упирается в уникальность пути.
            $existingMedia = \App\Bootstrap\BaseContainer::instance()->media()->findIdByPath($path);
            if ($existingMedia !== null) {
                $mediaMap[(int) ($item['id'] ?? 0)] = $existingMedia;

                continue;
            }

            $mediaMap[(int) ($item['id'] ?? 0)] = \App\Bootstrap\BaseContainer::instance()->media()->importCreate([
                'disk' => (string) ($item['disk'] ?? 'local'),
                'user_id' => $userMap[(int) ($item['user_id'] ?? 0)] ?? null,
                'purpose' => (string) ($item['purpose'] ?? 'post'),
                'path' => $path,
                'mime' => (string) ($item['mime'] ?? 'application/octet-stream'),
                'width' => (int) ($item['width'] ?? 0),
                'height' => (int) ($item['height'] ?? 0),
                'bytes' => (int) ($item['bytes'] ?? 0),
                'alt' => (string) ($item['alt'] ?? ''),
                'created_at' => (string) ($item['created_at'] ?? date('Y-m-d H:i:s')),
            ]);
            $mediaCount++;
        }

        return [$mediaMap, $mediaCount];
    }

    /**
     * @param array<int, mixed> $terms
     * @param array<int, int> $termMap карта исходный id => новый id
     * @return int число созданных терминов
     */
    private function importTerms(array $terms, int &$skipped, array &$termMap): int
    {
        $termCount = 0;
        $groupMap = [];

        foreach ($terms as $term) {
            $oldId = (int) ($term['id'] ?? 0);
            $taxonomy = (string) ($term['taxonomy'] ?? '');
            $slug = (string) ($term['slug'] ?? '');
            if ($oldId <= 0 || $slug === '' || !in_array($taxonomy, ['category', 'tag'], true)) {
                $skipped++;

                continue;
            }

            $locale = Locales::canonical((string) ($term['locale'] ?? ''));
            if ($locale === null) {
                $locale = ContentI18n::defaultLocale();
            }
            $oldGroup = trim((string) ($term['translation_group'] ?? ''));
            $group = $oldGroup !== '' ? ($groupMap[$oldGroup] ??= \App\Models\Taxonomy::newTranslationGroup()) : null;

            $taxonomyModel = \App\Bootstrap\BaseContainer::instance()->taxonomy();
            $existing = $taxonomyModel->findBySlugExact($taxonomy, $slug, $locale);
            if ($existing !== null) {
                $termMap[$oldId] = (int) $existing['id'];

                continue;
            }

            $newId = $taxonomyModel->createTaxonomy(
                $taxonomy,
                (string) ($term['name'] ?? $slug),
                $slug,
                (string) ($term['description'] ?? ''),
                isset($term['seo_title']) ? (string) $term['seo_title'] : null,
                isset($term['seo_description']) ? (string) $term['seo_description'] : null,
                isset($term['color']) ? (string) $term['color'] : null,
                $locale,
                $group,
            );
            if (isset($term['logo_path']) && trim((string) $term['logo_path']) !== '') {
                $taxonomyModel->setLogo($newId, (string) $term['logo_path']);
            }
            $termMap[$oldId] = $newId;
            $termCount++;
        }

        return $termCount;
    }

    /**
     * @param array<int, mixed> $entries
     * @param array<int, int> $userMap
     * @param array<int, int> $mediaMap
     * @param list<string> $warnings
     * @return array{0: array<int, int>, 1: int, 2: int} карта старых id, число записей и число страниц
     */
    private function importPosts(array $entries, array $userMap, array $mediaMap, int $fallbackAuthor, array &$warnings, int &$skipped): array
    {
        $postMap = [];
        $groupMap = [];
        $postsCount = 0;
        $pagesCount = 0;

        foreach ($entries as $entry) {
            $oldId = (int) ($entry['id'] ?? 0);
            if ($oldId <= 0) {
                $skipped++;

                continue;
            }

            // Тип переносим как есть; неизвестный пропускаем, а не превращаем в статью.
            $type = (string) ($entry['type'] ?? 'post');
            if (!EntryTypes::exists($type)) {
                $skipped++;
                $warnings[] = 'export.import_unknown_type';

                continue;
            }

            $status = in_array(($entry['status'] ?? 'draft'), ['draft', 'published', 'pending', 'trash'], true)
                ? (string) $entry['status']
                : 'draft';

            $visibility = self::importedVisibility($entry);
            if ($visibility['warning'] !== null) {
                $warnings[] = $visibility['warning'];
                if ($status !== 'trash') {
                    $status = 'draft';
                }
            }

            $pricing = self::importedPrice($entry);
            if ($pricing['warning'] !== null) {
                $warnings[] = $pricing['warning'];
                if ($status !== 'trash') {
                    $status = 'draft';
                }
            }

            $title = (string) ($entry['title'] ?? '');
            $locale = self::importedLocale($entry);
            $oldGroup = trim((string) ($entry['translation_group'] ?? ''));
            $translationGroup = null;
            if ($oldGroup !== '') {
                $translationGroup = $groupMap[$oldGroup] ??= Entry::newTranslationGroup();
            }
            $slug = $this->uniqueSlug((string) ($entry['slug'] ?? ''), $title, $locale);
            $contentJson = $entry['content_json'] ?? null;

            $postMap[$oldId] = \App\Bootstrap\BaseContainer::instance()->entry()->importCreate([
                'type' => $type,
                'locale' => $locale,
                'translation_group' => $translationGroup,
                'status' => $status,
                'visibility' => $visibility['visibility'],
                'price' => $pricing['price'],
                'currency' => $pricing['currency'],
                'title' => $title,
                'slug' => $slug,
                'excerpt' => (string) ($entry['excerpt'] ?? ''),
                'content_json' => $contentJson,
                'cover_id' => $mediaMap[(int) ($entry['cover_id'] ?? 0)] ?? null,
                'author_id' => $userMap[(int) ($entry['author_id'] ?? 0)] ?? ($fallbackAuthor > 0 ? $fallbackAuthor : null),
                'seo_title' => $entry['seo_title'] ?? null,
                'seo_description' => $entry['seo_description'] ?? null,
                'in_sitemap' => (int) ($entry['in_sitemap'] ?? 1),
                'is_pinned' => (int) ($entry['is_pinned'] ?? 0),
                'comments_closed' => (int) ($entry['comments_closed'] ?? 0),
                'published_at' => $entry['published_at'] ?? null,
                'created_at' => (string) ($entry['created_at'] ?? date('Y-m-d H:i:s')),
                'updated_at' => (string) ($entry['updated_at'] ?? date('Y-m-d H:i:s')),
                'deleted_at' => $entry['deleted_at'] ?? null,
            ]);

            if ($type === 'page') {
                $pagesCount++;
            } else {
                $postsCount++;
            }
        }

        return [$postMap, $postsCount, $pagesCount];
    }

    /**
     * @param array<int|string, mixed> $postMeta
     * @param array<int, int> $postMap
     */
    private function importPostMeta(array $postMeta, array $postMap): void
    {
        foreach ($postMeta as $meta) {
            $newPostId = $postMap[(int) ($meta['entry_id'] ?? $meta['post_id'] ?? 0)] ?? 0;
            $key = trim((string) ($meta['meta_key'] ?? ''));
            if ($newPostId <= 0 || !EntryMeta::isValidKey($key)) {
                continue;
            }

            $raw = (string) ($meta['meta_value'] ?? '');
            $decoded = json_decode($raw, true);
            $value = ($decoded === null && trim($raw) !== 'null') ? $raw : $decoded;
            if ($value === null) {
                continue;
            }

            try {
                \App\Bootstrap\BaseContainer::instance()->entryMeta()->set($newPostId, $key, $value);
            } catch (Throwable) {
                // Некорректное значение метаданных не должно срывать импорт.
            }
        }
    }

    /**
     * @param array<int|string, mixed> $postAuthors
     * @param array<int, int> $postMap
     * @param array<int, int> $userMap
     */
    private function importPostAuthors(array $postAuthors, array $postMap, array $userMap): void
    {
        foreach ($postAuthors as $row) {
            $newPostId = $postMap[(int) ($row['entry_id'] ?? $row['post_id'] ?? 0)] ?? 0;
            $newUserId = $userMap[(int) ($row['user_id'] ?? 0)] ?? 0;
            if ($newPostId <= 0 || $newUserId <= 0) {
                continue;
            }

            $role = trim((string) ($row['role'] ?? 'coauthor'));
            $role = mb_substr($role !== '' ? $role : 'coauthor', 0, 20);
            \App\Bootstrap\BaseContainer::instance()->entryAuthor()->attach($newPostId, $newUserId, $role);
        }
    }

    /**
     * @param array<int|string, mixed> $links
     * @param array<int, int> $postMap
     * @param array<int, int> $termMap
     * @param list<string> $warnings
     */
    private function importTermLinks(array $links, array $postMap, array $termMap, array &$warnings): void
    {
        foreach ($links as $oldPostId => $postTerms) {
            $newPostId = $postMap[(int) $oldPostId] ?? 0;
            if ($newPostId <= 0 || !is_array($postTerms)) {
                continue;
            }

            foreach ($postTerms as $term) {
                $taxonomy = (string) ($term['taxonomy'] ?? '');
                $slug = (string) ($term['slug'] ?? '');
                if ($taxonomy === '' || $slug === '') {
                    continue;
                }

                $oldTermId = (int) ($term['term_id'] ?? 0);
                if ($oldTermId > 0 && isset($termMap[$oldTermId])) {
                    $newTermId = $termMap[$oldTermId];
                } else {
                    $locale = Locales::canonical((string) ($term['locale'] ?? ''));
                    $found = \App\Bootstrap\BaseContainer::instance()->taxonomy()->findBySlugExact($taxonomy, $slug, $locale);
                    if ($found === null && $locale === null) {
                        $warnings[] = 'export.import_term_ambiguous';
                        $found = \App\Bootstrap\BaseContainer::instance()->taxonomy()->findBySlug($taxonomy, $slug);
                    }
                    if ($found === null) {
                        continue;
                    }
                    $newTermId = (int) $found['id'];
                }

                \App\Bootstrap\BaseContainer::instance()->taxonomy()->attachIgnore($newPostId, $newTermId);
            }
        }
    }

    /**
     * @param array<int, mixed> $comments
     * @param array<int, int> $postMap
     * @param array<int, int> $userMap
     * @return int число импортированных комментариев
     */
    private function importComments(array $comments, array $postMap, array $userMap, int &$skipped): int
    {
        $commentMap = [];
        $commentsCount = 0;
        $parents = [];
        /** @var array<int, list<int>> $bestCandidates новые entry_id => новые id комментариев с is_best */
        $bestCandidates = [];

        foreach ($comments as $comment) {
            $oldId = (int) ($comment['id'] ?? 0);
            $newPostId = $postMap[(int) ($comment['entry_id'] ?? $comment['post_id'] ?? 0)] ?? 0;
            if ($oldId <= 0 || $newPostId <= 0) {
                $skipped++;

                continue;
            }

            $status = in_array(($comment['status'] ?? 'approved'), ['pending', 'approved', 'spam'], true)
                ? (string) $comment['status']
                : 'approved';

            $commentMap[$oldId] = \App\Bootstrap\BaseContainer::instance()->comment()->importCreate([
                'entry_id' => $newPostId,
                'user_id' => $userMap[(int) ($comment['user_id'] ?? 0)] ?? null,
                'author_name' => $comment['author_name'] ?? null,
                'author_email' => $comment['author_email'] ?? null,
                'content' => (string) ($comment['content'] ?? ''),
                'status' => $status,
                'created_at' => (string) ($comment['created_at'] ?? date('Y-m-d H:i:s')),
                'updated_at' => (string) ($comment['updated_at'] ?? date('Y-m-d H:i:s')),
                'edited_at' => $comment['edited_at'] ?? null,
                'deleted_at' => $comment['deleted_at'] ?? null,
            ]);
            $parents[$oldId] = (int) ($comment['parent_id'] ?? 0);
            if (!empty($comment['is_best'])) {
                $bestCandidates[$newPostId][] = (int) $commentMap[$oldId];
            }
            $commentsCount++;
        }

        foreach ($parents as $oldId => $oldParent) {
            $newId = $commentMap[$oldId] ?? 0;
            $newParent = $commentMap[$oldParent] ?? 0;
            if ($newId > 0 && $newParent > 0) {
                \App\Bootstrap\BaseContainer::instance()->comment()->setParent($newId, $newParent);
            }
        }

        // Отметка лучшего ответа применяется после восстановления связей по
        // новым ID. У записи может быть только один лучший ответ, поэтому при
        // противоречивых данных берём первый подходящий (одобренный) ответ и
        // снимаем остальные отметки.
        foreach ($bestCandidates as $newPostId => $candidates) {
            foreach ($candidates as $newCommentId) {
                if (\App\Bootstrap\BaseContainer::instance()->comment()->setBest($newPostId, $newCommentId)) {
                    break;
                }
            }
        }

        return $commentsCount;
    }

    /**
     * @param array<int, mixed> $menu
     * @return int число импортированных пунктов меню
     */
    private function importMenu(array $menu, int &$skipped): int
    {
        $menuCount = 0;

        foreach ($menu as $item) {
            $label = trim((string) ($item['label'] ?? ''));
            if ($label === '') {
                $skipped++;

                continue;
            }

            \App\Bootstrap\BaseContainer::instance()->menuItem()->importCreate([
                'menu' => (string) ($item['menu'] ?? 'main'),
                'label' => $label,
                'url' => (string) ($item['url'] ?? '/'),
                'target' => (string) ($item['target'] ?? ''),
                'sort_order' => (int) ($item['sort_order'] ?? 0),
                'is_active' => (int) ($item['is_active'] ?? 1),
            ]);

            $menuCount++;
        }

        return $menuCount;
    }

    /**
     * Режим видимости записи из экспорта и предупреждение, если запись нельзя
     * публиковать без ручной проверки.
     *
     * Хеш пароля вырезан из экспорта, поэтому парольная запись переносится с
     * видимостью password, но без пароля: её нужно сохранить черновиком и задать
     * новый пароль. Неизвестный режим не угадываем — запись становится приватной
     * и остаётся черновиком до проверки. Старый архив без поля visibility считается
     * публичным (до появления режимов видимости записи были только публичными).
     *
     * @param array<string, mixed> $entry
     * @return array{visibility: string, warning: string|null}
     */
    public static function importedVisibility(array $entry): array
    {
        if (!array_key_exists('visibility', $entry)) {
            return ['visibility' => EntryAccess::PUBLIC, 'warning' => null];
        }

        $raw = $entry['visibility'];
        $visibility = is_string($raw) ? strtolower(trim($raw)) : '';

        if (!in_array($visibility, EntryAccess::VISIBILITIES, true)) {
            return ['visibility' => EntryAccess::PRIVATE, 'warning' => 'export.import_unknown_visibility'];
        }

        if ($visibility === EntryAccess::PASSWORD) {
            return ['visibility' => EntryAccess::PASSWORD, 'warning' => 'export.import_password_draft'];
        }

        return ['visibility' => $visibility, 'warning' => null];
    }

    /**
     * Язык записи из экспорта; у старых архивов без поля — язык по умолчанию.
     *
     * @param array<string, mixed> $entry
     */
    public static function importedLocale(array $entry): string
    {
        return Locales::canonical((string) ($entry['locale'] ?? '')) ?? ContentI18n::defaultLocale();
    }

    /**
     * Цена и валюта записи из экспорта. Если полей нет (старый архив) или
     * значения некорректны, стоимость восстановить нельзя: запись переносится
     * бесплатной черновиком с предупреждением, чтобы её проверили вручную.
     *
     * @param array<string, mixed> $entry
     * @return array{price: int, currency: string, warning: string|null}
     */
    public static function importedPrice(array $entry): array
    {
        if (!array_key_exists('price', $entry) && !array_key_exists('currency', $entry)) {
            return ['price' => 0, 'currency' => 'RUB', 'warning' => 'export.import_price_unknown_draft'];
        }

        $rawPrice = $entry['price'] ?? null;
        $rawCurrency = $entry['currency'] ?? null;
        $currency = is_string($rawCurrency) ? strtoupper(trim($rawCurrency)) : '';

        $price = null;
        if (is_int($rawPrice)) {
            $price = $rawPrice;
        } elseif (is_string($rawPrice) && preg_match('/^\d+$/', trim($rawPrice)) === 1) {
            $price = (int) trim($rawPrice);
        }

        if ($price === null
            || $price < 0
            || $price > EntryAccess::MAX_PRICE
            || ($price > 0 && $price < EntryAccess::MIN_PRICE)
            || !in_array($currency, EntryAccess::CURRENCIES, true)
        ) {
            return ['price' => 0, 'currency' => 'RUB', 'warning' => 'export.import_price_invalid_draft'];
        }

        return ['price' => $price, 'currency' => $currency, 'warning' => null];
    }

    /**
     * Прочитать export.json из ZIP или из отдельного файла.
     *
     * @return array{json:array<string,mixed>}|array{error:string}
     */
    private function payload(string $path, ?string $format = null): array
    {
        if (!is_file($path) || filesize($path) === 0 || filesize($path) > self::MAX_BYTES) {
            return ['error' => 'export.import_bad_file'];
        }

        // Формат приходит от вызывающего кода: у временного файла загрузки
        // расширения нет, поэтому по имени пути определять его нельзя.
        $extension = $format !== null
            ? strtolower($format)
            : strtolower(pathinfo($path, PATHINFO_EXTENSION));

        try {
            if ($extension === 'zip') {
                $raw = $this->fromZip($path);
            } else {
                $raw = (string) file_get_contents($path);
            }
        } catch (Throwable) {
            return ['error' => 'export.import_bad_file'];
        }

        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return ['error' => 'export.import_bad_json'];
        }

        $format = (string) ($json['meta']['format'] ?? '');
        if ($format !== self::FORMAT) {
            return ['error' => 'export.import_wrong_format'];
        }

        if ((int) ($json['meta']['format_version'] ?? 0) > 2) {
            return ['error' => 'export.import_newer_format'];
        }

        return ['json' => $json];
    }

    /** Роль для нового пользователя при импорте: не выше прав актора, иначе user. */
    private function importedRole(string $requested, int $actorId): string
    {
        if (!in_array($requested, RoleRegistry::BASE, true) && !isset(RoleRegistry::custom()[$requested])) {
            return 'user';
        }

        $actor = $actorId > 0 ? \App\Bootstrap\BaseContainer::instance()->userQuery()->findById($actorId) : null;
        $actorRole = $actor !== null ? \App\Bootstrap\BaseContainer::instance()->user()->role($actor) : '';
        if ($actorRole === '' || !RoleRegistry::canAssignRole($actorRole, null, $requested)) {
            return 'user';
        }

        if ($actorRole !== 'admin'
            && array_diff(Gate::roleCapabilities($requested), Gate::roleCapabilities($actorRole)) !== []
        ) {
            return 'user';
        }

        return $requested;
    }

    private function fromZip(string $path): string
    {
        if (class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('ZIP не открывается.');
            }

            $content = $zip->getFromName('export.json');
            $zip->close();

            if (!is_string($content)) {
                throw new RuntimeException('В архиве нет export.json.');
            }

            return $content;
        }

        if (!class_exists(PharData::class)) {
            throw new RuntimeException('Phar недоступен.');
        }

        // PharData определяет формат по расширению: временный файл загрузки
        // без .zip читаем через копию с правильным именем.
        $archivePath = $path;
        $temp = null;

        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'zip') {
            $temp = (string) tempnam(sys_get_temp_dir(), 'export') . '.zip';
            if (!@copy($path, $temp)) {
                throw new RuntimeException('Не удалось открыть архив.');
            }
            $archivePath = $temp;
        }

        try {
            $archive = new PharData($archivePath);
            if (!isset($archive['export.json'])) {
                throw new RuntimeException('В архиве нет export.json.');
            }

            return (string) $archive['export.json']->getContent();
        } finally {
            if ($temp !== null) {
                @unlink($temp);
            }
        }
    }

    private function uniqueSlug(string $slug, string $title, string $locale): string
    {
        $slug = trim($slug);
        if ($slug === '') {
            $slug = trim($title) !== '' ? $title : 'item-' . bin2hex(random_bytes(3));
        }

        return \App\Bootstrap\BaseContainer::instance()->entry()->uniqueSlug($slug, null, $locale);
    }

    private function uniqueUsername(string $username): string
    {
        $username = trim($username);
        if ($username === '') {
            $username = 'user';
        }

        $base = $username;
        $suffix = 1;

        while (\App\Bootstrap\BaseContainer::instance()->userQuery()->usernameExists($username)) {
            $suffix++;
            $username = $base . $suffix;
        }

        return $username;
    }
}
