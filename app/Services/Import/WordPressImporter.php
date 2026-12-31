<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Contracts\Database;
use App\Models\Comment;
use App\Models\Entry;
use App\Models\Taxonomy;
use App\Models\UserQuery;

/**
 * Импорт записей, страниц, рубрик, тегов и комментариев из WXR-файла WordPress.
 *
 * Повторный импорт безопасен для записей: если slug уже занят, элемент
 * пропускается и попадает в отчёт. Изображения остаются внешними ссылками.
 */
final class WordPressImporter
{
    /** @var array<string, int> */
    private array $usersByName = [];

    /** @var array<string, int> */
    private array $usersByEmail = [];

    /** @var array<string, int> */
    private array $terms = [];

    /** @var array<int, string> */
    private array $errors = [];

    private int $createdCategories = 0;
    private int $createdTags = 0;

    public function __construct(
        private readonly int $fallbackAuthorId,
        private readonly Database $database,
        private readonly Entry $entry,
        private readonly Comment $comment,
        private readonly Taxonomy $taxonomy,
        private readonly UserQuery $userQuery,
        private readonly WordPressHtml $wordpressHtml,
    ) {
    }

    /**
     * @return array{
     *   posts: int, pages: int, skipped: int, comments: int,
     *   categories: int, tags: int, errors: list<string>
     * }
     */
    public function importFile(string $path): array
    {
        return $this->importData(WordPressWxr::parseFile($path));
    }

    /**
     * @param array<string, mixed> $data результат WordPressWxr::parse()
     * @return array{posts: int, pages: int, skipped: int, comments: int, categories: int, tags: int, errors: list<string>}
     */
    public function importData(array $data): array
    {
        $this->preloadUsers();

        $stats = [
            'posts' => 0,
            'pages' => 0,
            'skipped' => 0,
            'comments' => 0,
            'categories' => 0,
            'tags' => 0,
            'errors' => [],
        ];

        foreach ($data['categories'] as $slug => $name) {
            $this->ensureTerm(\App\Models\Taxonomy::CATEGORY, (string) $slug, (string) $name);
        }
        foreach ($data['tags'] as $slug => $name) {
            $this->ensureTerm(\App\Models\Taxonomy::TAG, (string) $slug, (string) $name);
        }

        foreach ($data['posts'] as $item) {
            $beforeStats = $stats;
            $beforeTerms = $this->terms;
            $beforeCategories = $this->createdCategories;
            $beforeTags = $this->createdTags;
            $beforeComments = $this->importedComments;

            try {
                $this->database->transaction(function () use ($item, &$stats): void {
                    $postId = $this->importPost($item, $stats);
                    if ($postId !== null) {
                        $stats['comments'] += $this->importComments($postId, $item['comments'] ?? []);
                    }
                });
            } catch (\Throwable $e) {
                // Откат публикации вместе со связями и комментариями: повтор
                // импорта не должен видеть «уже созданный» неполный материал.
                $stats = $beforeStats;
                $this->terms = $beforeTerms;
                $this->createdCategories = $beforeCategories;
                $this->createdTags = $beforeTags;
                $this->importedComments = $beforeComments;
                $this->errors[] = (string) ($item['title'] ?? '') . ': ' . $e->getMessage();
            }
        }

        $stats['categories'] = $this->createdCategories;
        $stats['tags'] = $this->createdTags;
        $stats['errors'] = array_slice($this->errors, 0, 20);

        return $stats;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, int> $stats
     */
    private function importPost(array $item, array &$stats): ?int
    {
        $type = (string) ($item['type'] ?? 'post');
        $title = trim((string) ($item['title'] ?? ''));
        $title = $title !== '' ? $title : 'Без названия';

        $slug = trim((string) ($item['slug'] ?? ''));
        $slug = $slug !== '' ? Entry::makeSlug($slug) : Entry::makeSlug($title);
        if ($slug === '') {
            $slug = 'import-' . bin2hex(random_bytes(3));
        }

        if ($this->entry->slugExists($slug)) {
            $stats['skipped']++;
            return null;
        }

        $wpStatus = (string) ($item['status'] ?? 'draft');
        // Статьи под паролем WordPress не публикуем: сохраняем черновиком до решения владельца.
        $protected = (bool) ($item['password_protected'] ?? false);
        $published = !$protected && in_array($wpStatus, ['publish', 'future'], true);
        $publishedAt = null;
        if ($published) {
            $publishedAt = $this->date((string) ($item['date'] ?? '')) ?? date('Y-m-d H:i:s');
        }
        if ($protected) {
            $this->errors[] = $title . ': защищено паролем в WordPress — импортировано черновиком';
        }

        $contentJson = $this->wordpressHtml->toEditorJson((string) ($item['content'] ?? ''));
        $excerpt = trim(html_entity_decode(strip_tags((string) ($item['excerpt'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $excerpt = $excerpt !== '' ? mb_substr($excerpt, 0, 500) : null;

        $postId = $this->entry->createPost([
            'type' => $type,
            'status' => $published ? 'published' : 'draft',
            'title' => mb_substr($title, 0, 255),
            'slug' => $slug,
            'excerpt' => $excerpt,
            'content_json' => $contentJson,
            'author_id' => $this->authorId((string) ($item['author'] ?? '')),
            'published_at' => $publishedAt,
            'in_sitemap' => 1,
            'is_pinned' => 0,
            'comments_closed' => 0,
        ]);

        foreach ((array) ($item['categories'] ?? []) as $slugCat => $nameCat) {
            $termId = $this->ensureTerm(\App\Models\Taxonomy::CATEGORY, (string) $slugCat, (string) $nameCat);
            $this->attach($postId, $termId);
        }
        foreach ((array) ($item['tags'] ?? []) as $slugTag => $nameTag) {
            $termId = $this->ensureTerm(\App\Models\Taxonomy::TAG, (string) $slugTag, (string) $nameTag);
            $this->attach($postId, $termId);
        }

        if ($type === 'page') {
            $stats['pages']++;
        } else {
            $stats['posts']++;
        }

        return $postId;
    }

    /**
     * @param list<array<string, mixed>> $comments
     */
    private function importComments(int $postId, array $comments): int
    {
        $map = [];
        $imported = 0;

        foreach ($comments as $comment) {
            $approved = (string) ($comment['approved'] ?? '0');
            if ($approved === 'trash') {
                continue;
            }

            $status = match ($approved) {
                '1' => Comment::STATUS_APPROVED,
                'spam' => Comment::STATUS_SPAM,
                default => Comment::STATUS_PENDING,
            };

            $email = trim((string) ($comment['email'] ?? ''));
            $date = $this->date((string) ($comment['date'] ?? ''));

            $id = $this->comment->create([
                'entry_id' => $postId,
                'parent_id' => null,
                'user_id' => $this->userIdByEmail($email),
                'author_name' => mb_substr(trim((string) ($comment['author'] ?? 'Гость')), 0, 100),
                'author_email' => mb_substr($email, 0, 150),
                'content' => mb_substr((string) ($comment['content'] ?? ''), 0, 5000),
                'status' => $status,
                'created_at' => $date,
                'updated_at' => $date,
            ]);

            $wpId = (int) ($comment['wp_id'] ?? 0);
            if ($wpId > 0) {
                $map[$wpId] = $id;
            }
            $this->importedComments[] = [$id, (int) ($comment['parent'] ?? 0)];
            $imported++;
        }

        foreach ($this->importedComments as [$id, $parent]) {
            if ($parent > 0 && isset($map[$parent])) {
                $this->comment->setParent($id, $map[$parent]);
            }
        }
        $this->importedComments = [];

        return $imported;
    }

    /** @var list<array{0:int,1:int}> */
    private array $importedComments = [];

    private function ensureTerm(string $taxonomy, string $slug, string $name): int
    {
        $slug = $slug !== '' ? Entry::makeSlug($slug) : Entry::makeSlug($name);
        $name = trim($name) !== '' ? trim($name) : $slug;
        $key = $taxonomy . ':' . $slug;

        if (isset($this->terms[$key])) {
            return $this->terms[$key];
        }

        $existing = $this->taxonomy->findBySlug($taxonomy, $slug);
        if ($existing !== null) {
            return $this->terms[$key] = (int) $existing['id'];
        }

        $id = $this->taxonomy->createTaxonomy($taxonomy, mb_substr($name, 0, 100), $slug);
        if ($taxonomy === \App\Models\Taxonomy::CATEGORY) {
            $this->createdCategories++;
        } else {
            $this->createdTags++;
        }
        $this->terms[$key] = $id;

        return $id;
    }

    private function attach(int $postId, int $termId): void
    {
        $this->taxonomy->attachIgnore($postId, $termId);
    }

    private function preloadUsers(): void
    {
        $rows = $this->userQuery->allActiveForImport();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $this->usersByName[mb_strtolower((string) $row['username'])] = (int) $row['id'];
            $this->usersByEmail[mb_strtolower((string) $row['email'])] = (int) $row['id'];
        }
    }

    private function authorId(string $login): int
    {
        $login = mb_strtolower(trim($login));

        return $login !== '' && isset($this->usersByName[$login])
            ? $this->usersByName[$login]
            : $this->fallbackAuthorId;
    }

    private function userIdByEmail(string $email): ?int
    {
        $email = mb_strtolower(trim($email));

        return $email !== '' && isset($this->usersByEmail[$email]) ? $this->usersByEmail[$email] : null;
    }

    private function date(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || $value === '0000-00-00 00:00:00') {
            return null;
        }

        $ts = strtotime($value);

        return $ts === false ? null : date('Y-m-d H:i:s', $ts);
    }
}
