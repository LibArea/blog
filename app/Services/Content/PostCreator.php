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
 * Создание записи из готовых полей — без привязки к админке.
 *
 * Сервис проверяет заголовок и контент EditorJS, подбирает свободный slug,
 * сохраняет запись, рубрику и теги в одной транзакции, пишет начальную
 * ревизию и вызывает хук `post.saved`. Подходит контроллерам плагинов,
 * публикующим записи с фронта.
 */
final class PostCreator
{
    public const MAX_TITLE = PostInput::MAX_TITLE;
    public const MAX_EXCERPT = PostInput::MAX_EXCERPT;
    public const MAX_TAGS = PostInput::MAX_TAGS;
    public const MAX_TAG_LENGTH = PostInput::MAX_TAG_LENGTH;

    /**
     * Создать запись.
     *
     * Ожидаемые ключи $input: title, slug, excerpt, content_json (сырой JSON EditorJS),
     * status (draft|published), category_id, tags (строка через запятую или массив),
     * cover_id, seo_title, seo_description, published_at (пусто — сейчас, будущая дата — расписание),
     * co_author_ids (список id соавторов; владелец и несуществующие id отбрасываются),
     * is_pinned, comments_closed (флаги 0/1).
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, errors: list<string>, id: ?int, slug: ?string, status: string}
     */
    public function create(array $input, int $authorId): array
    {
        if ($authorId < 1) {
            return [
                'ok' => false,
                'errors' => ['author_required'],
                'id' => null,
                'slug' => null,
                'status' => (string) ($input['status'] ?? 'draft') === 'published' ? 'published' : 'draft',
            ];
        }

        $prepared = PostInput::prepare($input);
        if (!$prepared['ok'] || $prepared['data'] === null) {
            return [
                'ok' => false,
                'errors' => $prepared['errors'],
                'id' => null,
                'slug' => null,
                'status' => (string) ($input['status'] ?? 'draft') === 'published' ? 'published' : 'draft',
            ];
        }

        $data = $prepared['data'];
        $coAuthorIds = $this->coAuthorIds($input);
        $isPinned = (int) (bool) ($input['is_pinned'] ?? 0);
        $commentsClosed = (int) (bool) ($input['comments_closed'] ?? 0);
        $id = Db::transaction(function () use ($data, $authorId, $coAuthorIds, $isPinned, $commentsClosed): int {
            $id = Post::createPost([
                'type' => $data['type'],
                'status' => $data['status'],
                'visibility' => $data['visibility'],
                'password_hash' => $data['password_hash'],
                'title' => $data['title'],
                'slug' => $data['slug'],
                'excerpt' => $data['excerpt'],
                'content_json' => $data['content_json'],
                'price' => $data['price'],
                'currency' => $data['currency'],
                'author_id' => $authorId,
                'cover_id' => $data['cover_id'],
                'seo_title' => $data['seo_title'],
                'seo_description' => $data['seo_description'],
                'published_at' => $data['published_at'],
                'is_pinned' => $isPinned,
                'comments_closed' => $commentsClosed,
            ]);

            PostTaxonomies::sync($id, $data['category_id'], $data['tags']);
            PostAuthor::sync($id, $coAuthorIds, $authorId);

            $created = PostAdminQuery::findForEdit($id);
            if ($created !== null) {
                PostRevision::snapshot($id, $created, $authorId, 'create');
            }

            return $id;
        });

        $created = PostAdminQuery::findForEdit($id);
        if ($created !== null) {
            PageCache::forgetTags(CacheInvalidator::forPostGroup(PostAdminQuery::translationGroupIds($created)));
        }

        BaseContainer::instance()->hooks()->doAction(Hooks::POST_SAVED, $id, $data, true);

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
