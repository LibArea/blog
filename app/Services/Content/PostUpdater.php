<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Bootstrap\BaseContainer;
use App\Models\Db;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\PostRevision;
use App\Models\PostSlug;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\Hooks\Hooks;
use App\Services\Webmention\WebmentionOutgoingService;

/**
 * Редактирование записи из готовых полей — без привязки к админке.
 *
 * Сохраняет запись с проверкой версии, помнит прежний slug, обновляет рубрику
 * и теги, пишет ревизию и вызывает `post.saved`. Обложка, SEO, дата публикации
 * и соавторы обновляются, если переданы; остальные поля (закрепление, комментарии)
 * сохраняются как были.
 */
final class PostUpdater
{
    /**
     * Обновить запись.
     *
     * @param array<string, mixed> $input те же ключи, что у PostCreator::create(); отсутствие ключа
     *                                    visibility/price/currency/co_author_ids/флагов сохраняет прежние значения
     * @return array{ok: bool, errors: list<string>, id: ?int, slug: ?string, status: string}
     */
    public function update(int $id, array $input, int $userId, ?int $expectedVersion = null): array
    {
        $post = PostAdminQuery::findForEdit($id);
        if ($post === null || (string) ($post['type'] ?? '') !== 'post') {
            return ['ok' => false, 'errors' => ['not_found'], 'id' => null, 'slug' => null, 'status' => 'draft'];
        }

        if ($userId < 1) {
            return [
                'ok' => false,
                'errors' => ['author_required'],
                'id' => $id,
                'slug' => (string) ($post['slug'] ?? ''),
                'status' => (string) ($post['status'] ?? 'draft'),
            ];
        }

        $prepared = PostInput::prepare($input, $id);
        if (!$prepared['ok'] || $prepared['data'] === null) {
            return [
                'ok' => false,
                'errors' => $prepared['errors'],
                'id' => $id,
                'slug' => (string) ($post['slug'] ?? ''),
                'status' => (string) ($post['status'] ?? 'draft'),
            ];
        }

        $data = $prepared['data'];
        $oldSlug = (string) ($post['slug'] ?? '');
        $has = static fn (string $key): bool => array_key_exists($key, $input);

        $updateData = [
            'type' => 'post',
            'status' => $data['status'],
            'title' => $data['title'],
            'slug' => $data['slug'],
            'excerpt' => $data['excerpt'],
            'content_json' => $data['content_json'],
            // Поля, которых нет во входе, сохраняются как были: плагин/API
            // может присылать только заголовок, текст и таксономии.
            'cover_id' => $has('cover_id') ? $data['cover_id'] : ((int) ($post['cover_id'] ?? 0) ?: null),
            'seo_title' => $has('seo_title') ? $data['seo_title'] : ($post['seo_title'] ?? null),
            'seo_description' => $has('seo_description') ? $data['seo_description'] : ($post['seo_description'] ?? null),
            'in_sitemap' => (int) ($post['in_sitemap'] ?? 1),
            'is_pinned' => $has('is_pinned')
                ? (int) (bool) $input['is_pinned']
                : (int) ($post['is_pinned'] ?? 0),
            'comments_closed' => $has('comments_closed')
                ? (int) (bool) $input['comments_closed']
                : (int) ($post['comments_closed'] ?? 0),
            // null при status=published сохраняет прежнюю дату (или ставит NOW()).
            'published_at' => $has('published_at') ? $data['published_at'] : null,
        ];

        if ($has('visibility')) {
            $updateData['visibility'] = $data['visibility'];
            $updateData['password_hash'] = $data['password_hash'];
        }
        if ($has('price')) {
            $updateData['price'] = $data['price'];
        }
        if ($has('currency')) {
            $updateData['currency'] = $data['currency'];
        }

        $locale = (string) ($post['locale'] ?? '');
        $coAuthorIds = $has('co_author_ids') ? $this->coAuthorIds($input) : null;
        $ownerId = (int) ($post['author_id'] ?? 0);
        $updated = Db::transaction(function () use ($id, $updateData, $oldSlug, $data, $expectedVersion, $userId, $locale, $coAuthorIds, $ownerId): bool {
            if (!Post::updatePost($id, $updateData, $expectedVersion)) {
                return false;
            }

            PostSlug::remember($id, $oldSlug, $data['slug'], $locale);
            PostTaxonomies::sync($id, $data['category_id'], $data['tags']);
            if ($coAuthorIds !== null) {
                PostAuthor::sync($id, $coAuthorIds, $ownerId);
            }

            $saved = PostAdminQuery::findForEdit($id);
            if ($saved !== null) {
                PostRevision::snapshot($id, $saved, $userId, 'save');
            }

            return true;
        });

        if (!$updated) {
            return [
                'ok' => false,
                'errors' => ['version_conflict'],
                'id' => $id,
                'slug' => (string) ($post['slug'] ?? ''),
                'status' => (string) ($post['status'] ?? 'draft'),
            ];
        }

        $saved = PostAdminQuery::findForEdit($id);
        if ($saved !== null) {
            PageCache::forgetTags(CacheInvalidator::forPostGroup(PostAdminQuery::translationGroupIds($saved)));
        }

        BaseContainer::instance()->hooks()->doAction(Hooks::POST_SAVED, $id, $data, false);

        if ($data['status'] === 'published') {
            (new WebmentionOutgoingService())->enqueueForPost(array_merge($data, ['id' => $id]));
        }

        return [
            'ok' => true,
            'errors' => [],
            'id' => $id,
            'slug' => $data['slug'],
            'status' => $data['status'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return list<int>
     */
    private function coAuthorIds(array $input): array
    {
        $raw = $input['co_author_ids'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $raw),
            static fn (int $id): bool => $id > 0
        )));
    }
}
