<?php

declare(strict_types=1);

use App\Models\Entry;
use App\Services\Content\EntryCreator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Проверки EntryCreator без базы: коды ошибок валидации до обращения к БД.
 */
final class EntryCreatorTest extends TestCase
{
    public function testEmptyTitleAndContentReturnCodes(): void
    {
        $result = (new EntryCreator())->create([
            'title' => '',
            'content_json' => '',
        ], 1);

        $this->assertFalse($result['ok']);
        $this->assertNull($result['id']);
        $this->assertSame(['title_required', 'content_empty'], $result['errors']);
    }

    public function testLongTitleAndBrokenJsonReturnCodes(): void
    {
        $result = (new EntryCreator())->create([
            'title' => str_repeat('а', 201),
            'content_json' => '{broken',
        ], 1);

        $this->assertFalse($result['ok']);
        $this->assertSame(['title_too_long', 'content_invalid'], $result['errors']);
    }

    public function testTooManyBlocksAndEmptyBlocks(): void
    {
        $manyBlocks = array_fill(0, 501, ['type' => 'paragraph', 'data' => ['text' => 'x']]);
        $result = (new EntryCreator())->create([
            'title' => 'Много блоков',
            'content_json' => json_encode(['time' => 1, 'blocks' => $manyBlocks], JSON_UNESCAPED_UNICODE),
        ], 1);

        $this->assertFalse($result['ok']);
        $this->assertSame(['content_too_many_blocks'], $result['errors']);

        $empty = (new EntryCreator())->create([
            'title' => 'Пустой список',
            'content_json' => '{"time":0,"blocks":[]}',
        ], 1);

        $this->assertFalse($empty['ok']);
        $this->assertSame(['content_empty'], $empty['errors']);
    }

    public function testExtendedFieldsReturnValidationCodes(): void
    {
        $content = json_encode([
            'time' => 1,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст']]],
        ], JSON_UNESCAPED_UNICODE);

        $result = (new EntryCreator())->create([
            'title' => 'Запись с ошибками полей',
            'content_json' => $content,
            'status' => 'published',
            'seo_title' => str_repeat('a', 192),
            'seo_description' => str_repeat('b', 256),
            'published_at' => 'not-a-date',
        ], 1);

        $this->assertFalse($result['ok']);
        $this->assertSame(
            ['seo_title_too_long', 'seo_description_too_long', 'published_at_invalid'],
            $result['errors']
        );
    }

    public function testPreviewUrlUsesIdAndSignature(): void
    {
        $post = new Entry(new MockDatabase());
        $url = $post->previewUrl(42);

        $this->assertMatchesRegularExpression('#^/preview/42/[a-f0-9]{32}$#', $url);
        $this->assertStringEndsWith($post->previewToken(42), $url);
    }

    public function testAuthorIsRequired(): void
    {
        $content = json_encode([
            'time' => 1,
            'blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Текст']]],
        ], JSON_UNESCAPED_UNICODE);

        $result = (new EntryCreator())->create([
            'title' => 'Запись',
            'content_json' => $content,
        ], 0);

        $this->assertFalse($result['ok']);
        $this->assertSame(['author_required'], $result['errors']);
    }
}
