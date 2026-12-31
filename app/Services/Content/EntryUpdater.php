<?php

declare(strict_types=1);

namespace App\Services\Content;

/**
 * Редактирование записи из готовых полей — без привязки к админке.
 *
 * Сохраняет запись с проверкой версии, помнит прежний slug, обновляет рубрику
 * и теги, пишет ревизию и вызывает `entry.saved` (`Hooks::ENTRY_SAVED`). Обложка, SEO, дата публикации
 * и соавторы обновляются, если переданы; остальные поля (закрепление, комментарии)
 * сохраняются как были.
 */
final class EntryUpdater
{
    public function __construct(
        private readonly \App\Models\EntryAdminQuery $entries,
        private readonly EntryPersistence $persistence,
        private readonly EntrySaveEvents $events,
        private readonly EntryInput $entryInput,
    ) {
    }

    /**
     * Обновить запись.
     *
     * @param array<string, mixed> $input те же ключи, что у EntryCreator::create(); отсутствие ключа
     *                                    visibility/price/currency/co_author_ids/флагов сохраняет прежние значения
     * @return array{ok: bool, errors: list<string>, id: ?int, slug: ?string, status: string}
     */
    public function update(int $id, array $input, int $userId, ?int $expectedVersion = null): array
    {
        $post = $this->entries->findForEdit($id);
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

        $locale = trim((string) ($post['locale'] ?? ''));
        $taxonomyLocale = $locale !== '' ? $locale : null;
        $prepared = $this->entryInput->prepare($input, $id, $taxonomyLocale);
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
            // null при status=published сохраняет прежнюю дату; явно очищенное
            // поле в форме означает «опубликовать сейчас».
            'published_at' => $has('published_at') ? $data['published_at'] : null,
            'publish_now' => $has('published_at')
                && $data['status'] === 'published'
                && trim((string) ($input['published_at'] ?? '')) === '',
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

        $coAuthorIds = $has('co_author_ids') ? EntryInput::coAuthorIds($input) : null;
        $ownerId = (int) ($post['author_id'] ?? 0);
        $updated = $this->persistence->update(
            $id,
            $updateData,
            $expectedVersion,
            $oldSlug,
            $locale,
            $data['category_id'],
            $data['tags'],
            $coAuthorIds,
            $ownerId,
            $userId,
            $taxonomyLocale
        );

        if (!$updated) {
            return [
                'ok' => false,
                'errors' => ['version_conflict'],
                'id' => $id,
                'slug' => (string) ($post['slug'] ?? ''),
                'status' => (string) ($post['status'] ?? 'draft'),
            ];
        }

        $this->events->dispatch($id, $data, false, webmention: true);

        return [
            'ok' => true,
            'errors' => [],
            'id' => $id,
            'slug' => $data['slug'],
            'status' => $data['status'],
        ];
    }
}
