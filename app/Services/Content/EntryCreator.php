<?php

declare(strict_types=1);

namespace App\Services\Content;

/**
 * Создание записи из готовых полей — без привязки к админке.
 *
 * Сервис проверяет заголовок и контент EditorJS, подбирает свободный slug,
 * сохраняет запись, рубрику и теги в одной транзакции, пишет начальную
 * ревизию и вызывает хук `entry.saved` (`Hooks::ENTRY_SAVED`). Подходит контроллерам плагинов,
 * публикующим записи с фронта.
 */
final class EntryCreator
{
    public function __construct(
        private readonly EntryPersistence $persistence,
        private readonly EntrySaveEvents $events,
        private readonly EntryInput $entryInput,
    ) {
    }

    public const MAX_TITLE = EntryInput::MAX_TITLE;
    public const MAX_EXCERPT = EntryInput::MAX_EXCERPT;
    public const MAX_TAGS = EntryInput::MAX_TAGS;
    public const MAX_TAG_LENGTH = EntryInput::MAX_TAG_LENGTH;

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

        $prepared = $this->entryInput->prepare($input);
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
        $coAuthorIds = EntryInput::coAuthorIds($input);
        $isPinned = (int) (bool) ($input['is_pinned'] ?? 0);
        $commentsClosed = (int) (bool) ($input['comments_closed'] ?? 0);
        $id = $this->persistence->create(
            [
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
                'cover_id' => $data['cover_id'],
                'seo_title' => $data['seo_title'],
                'seo_description' => $data['seo_description'],
                'published_at' => $data['published_at'],
                'is_pinned' => $isPinned,
                'comments_closed' => $commentsClosed,
            ],
            $authorId,
            $data['category_id'],
            $data['tags'],
            $coAuthorIds
        );

        $this->events->dispatch($id, $data, true, webmention: true);

        return [
            'ok' => true,
            'errors' => [],
            'id' => $id,
            'slug' => $data['slug'],
            'status' => $data['status'],
        ];
    }
}
