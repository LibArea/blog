<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use App\Models\PostContent;

final class PostTextTest extends TestCase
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
        $text = PostContent::plainText($this->content());

        $this->assertSame("Тело записи\necho 1;", $text);
        $this->assertStringNotContainsString('paragraph', $text);
        $this->assertStringNotContainsString('blocks', $text);
    }

    public function testSearchableTextIncludesTitle(): void
    {
        $text = PostContent::searchableText('Заголовок', $this->content());

        $this->assertStringStartsWith('Заголовок', $text);
        $this->assertStringContainsString('Тело записи', $text);
    }

    public function testSearchableTextWithoutBodyIsTitleOnly(): void
    {
        $this->assertSame('Только заголовок', PostContent::searchableText('Только заголовок', null));
    }

    public function testBrokenJsonGivesEmptyText(): void
    {
        $this->assertSame('', PostContent::plainText('{oops'));
        $this->assertSame('', PostContent::plainText(''));
    }

    public function testReadingTimeIsAtLeastOneMinute(): void
    {
        $this->assertSame(1, PostContent::readingForContent($this->content()));
    }
}
