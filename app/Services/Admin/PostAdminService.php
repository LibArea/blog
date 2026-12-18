<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Db;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\PostAutosave;
use App\Models\PostRevision;
use App\Models\PostSlug;

/**
 * Общие сценарии сохранения записей в админке: создание, обновление с
 * проверкой версии, соавторы, таксономии, снимок ревизии и автосохранение
 * при конфликте версий. Используется PostController и TypeRecordsController.
 */
final class PostAdminService
{
    public function __construct(private readonly PostFormService $forms)
    {
    }

    /**
     * Создать запись и связанные данные в одной транзакции.
     *
     * @param array<string, mixed> $data
     * @param \Closure(int): void|null $afterCreate дополнительные поля типа
     */
    public function create(array $data, int $userId, ?\Closure $afterCreate = null): int
    {
        return (int) Db::transaction(function () use ($data, $userId, $afterCreate): int {
            $id = Post::createPost($data + ['author_id' => $userId]);
            $this->forms->syncTaxonomies($id, $this->categoryId($data), $this->tags($data));

            if ($afterCreate !== null) {
                $afterCreate($id);
            }

            PostAuthor::sync($id, $this->forms->coAuthorIds(), $userId);
            $this->snapshot($id, $userId, 'create');

            return $id;
        });
    }

    /**
     * Обновить запись с проверкой оптимистичной версии.
     *
     * @param array<string, mixed> $post текущая строка записи
     * @param array<string, mixed> $data новые данные
     * @param \Closure(int): void|null $beforeSnapshot дополнительные поля типа
     */
    public function update(
        int $id,
        array $post,
        array $data,
        ?int $expectedVersion,
        int $userId,
        ?\Closure $beforeSnapshot = null
    ): bool {
        return (bool) Db::transaction(function () use ($id, $post, $data, $expectedVersion, $userId, $beforeSnapshot): bool {
            if (!Post::updatePost($id, $data, $expectedVersion)) {
                return false;
            }

            PostSlug::remember($id, (string) ($post['slug'] ?? ''), (string) ($data['slug'] ?? ''));
            $this->forms->syncTaxonomies($id, $this->categoryId($data), $this->tags($data));

            if ($beforeSnapshot !== null) {
                $beforeSnapshot($id);
            }

            PostAuthor::sync($id, $this->forms->coAuthorIds(), (int) ($post['author_id'] ?? 0));
            $this->snapshot($id, $userId, 'save');

            return true;
        });
    }

    /**
     * Сохранить присланный вариант при конфликте версий в автосохранение.
     *
     * @param array<string, mixed> $data
     */
    public function saveConflictAutosave(int $postId, array $data, int $userId): void
    {
        $content = $data['content_json'] ?? null;
        if (!is_string($content) || $content === '') {
            return;
        }

        PostAutosave::save($postId, [
            'title' => (string) ($data['title'] ?? ''),
            'excerpt' => isset($data['excerpt']) && is_string($data['excerpt']) ? $data['excerpt'] : null,
            'content_json' => $content,
        ], $userId);
    }

    /** @param array<string, mixed> $data */
    private function categoryId(array $data): ?int
    {
        return isset($data['category_id']) && is_int($data['category_id']) ? $data['category_id'] : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function tags(array $data): array
    {
        $tags = $data['tags'] ?? [];
        if (!is_array($tags)) {
            return [];
        }

        return array_values(array_map('strval', $tags));
    }

    private function snapshot(int $postId, int $userId, string $reason): void
    {
        $row = PostAdminQuery::findForEdit($postId);
        if ($row !== null) {
            PostRevision::snapshot($postId, $row, $userId, $reason);
        }
    }
}
