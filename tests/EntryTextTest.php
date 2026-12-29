<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use App\Models\EntryContent;

final class EntryTextTest extends TestCase
{
    private function content(): string
    {
        return (string) json_encode([
            'blocks' => [
                ['type' => 'paragraph', 'data' => ['text' => 'Тело записи']],
                ['type' => 'code', 'data' => ['code' => 'echo 1;']],
            ],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function testPlainTextTakesOnlyBlockData(): void
    {
        $text = EntryContent::plainText($this->content());

        $this->assertSame("Тело записи\necho 1;", $text);
        $this->assertStringNotContainsString('paragraph', $text);
        $this->assertStringNotContainsString('blocks', $text);
    }

    public function testSearchableTextIncludesTitle(): void
    {
        $text = EntryContent::searchableText('Заголовок', $this->content());

        $this->assertStringStartsWith('Заголовок', $text);
        $this->assertStringContainsString('Тело записи', $text);
    }

    public function testSearchableTextWithoutBodyIsTitleOnly(): void
    {
        $this->assertSame('Только заголовок', EntryContent::searchableText('Только заголовок', null));
    }

    public function testBrokenJsonGivesEmptyText(): void
    {
        $this->assertSame('', EntryContent::plainText('{oops'));
        $this->assertSame('', EntryContent::plainText(''));
    }

    public function testReadingTimeIsAtLeastOneMinute(): void
    {
        $this->assertSame(1, EntryContent::readingForContent($this->content()));
    }

    public function testExcerptStripsInlineMarkup(): void
    {
        $json = (string) json_encode([
            'blocks' => [[
                'type' => 'paragraph',
                'data' => ['text' => '<b>EMOM</b> — это <i>Every Minute On the Minute</i> («каждую минуту в начале минуты»).'],
            ]],
        ], JSON_UNESCAPED_UNICODE);

        $excerpt = EntryContent::cardExcerpt(['content_json' => $json]);

        $this->assertStringNotContainsString('<b>', $excerpt);
        $this->assertStringNotContainsString('<i>', $excerpt);
        $this->assertStringStartsWith('EMOM — это Every Minute On the Minute', $excerpt);
    }

    public function testExcerptTurnsLineBreaksIntoSpaces(): void
    {
        $json = (string) json_encode([
            'blocks' => [[
                'type' => 'paragraph',
                'data' => ['text' => 'Первая строка<br>вторая строка'],
            ]],
        ], JSON_UNESCAPED_UNICODE);

        $this->assertSame('Первая строка вторая строка', EntryContent::cardExcerpt(['content_json' => $json]));
    }

    public function testExplicitExcerptIsCleanedToo(): void
    {
        $excerpt = EntryContent::cardExcerpt(['excerpt' => 'Текст с <b>тегом</b> и&nbsp;сущностью']);

        $this->assertSame('Текст с тегом и сущностью', $excerpt);
    }

    public function testSearchTextHasNoMarkup(): void
    {
        $json = (string) json_encode([
            'blocks' => [[
                'type' => 'paragraph',
                'data' => ['text' => 'Слово <b>жирное</b> слово'],
            ]],
        ], JSON_UNESCAPED_UNICODE);

        $text = EntryContent::searchableText('Заголовок', $json);

        $this->assertStringNotContainsString('<b>', $text);
        $this->assertStringContainsString('жирное', $text);
    }
}
