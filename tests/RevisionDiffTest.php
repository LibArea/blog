<?php

declare(strict_types=1);

use App\Services\RevisionDiff;
use PHPUnit\Framework\TestCase;

final class RevisionDiffTest extends TestCase
{
    private function blocks(array $texts): string
    {
        $blocks = [];
        foreach ($texts as $i => $text) {
            $blocks[] = ['type' => 'paragraph', 'data' => ['text' => $text]];
        }

        return (string) json_encode(['blocks' => $blocks], JSON_UNESCAPED_UNICODE);
    }

    public function testIdenticalVersionsHaveNoChanges(): void
    {
        $version = [
            'title' => 'Заголовок',
            'excerpt' => 'Описание',
            'seo_title' => 'SEO',
            'seo_description' => 'SEO-описание',
            'content_json' => $this->blocks(['Первый', 'Второй']),
        ];

        $this->assertSame([], (new RevisionDiff())->compare($version, $version));
    }

    public function testChangedFieldsAreReported(): void
    {
        $rows = (new RevisionDiff())->compare(
            ['title' => 'Старый', 'excerpt' => 'Описание', 'seo_title' => '', 'seo_description' => ''],
            ['title' => 'Новый', 'excerpt' => 'Описание', 'seo_title' => 'SEO', 'seo_description' => '']
        );

        $this->assertCount(2, $rows);
        $this->assertSame('Заголовок', $rows[0]['label']);
        $this->assertSame('changed', $rows[0]['type']);
        $this->assertSame('Старый', $rows[0]['from']);
        $this->assertSame('Новый', $rows[0]['to']);
        $this->assertSame('SEO-заголовок', $rows[1]['label']);
        $this->assertSame('', $rows[1]['from']);
        $this->assertSame('SEO', $rows[1]['to']);
    }

    public function testWhitespaceOnlyDifferenceIsIgnored(): void
    {
        $rows = (new RevisionDiff())->compare(
            ['title' => '  Заголовок  '],
            ['title' => 'Заголовок']
        );

        $this->assertSame([], $rows);
    }

    public function testAddedBlockIsReported(): void
    {
        $rows = (new RevisionDiff())->compare(
            ['content_json' => $this->blocks(['Первый'])],
            ['content_json' => $this->blocks(['Первый', 'Второй'])]
        );

        $this->assertCount(1, $rows);
        $this->assertSame('Блок 2', $rows[0]['label']);
        $this->assertSame('added', $rows[0]['type']);
        $this->assertSame('', $rows[0]['from']);
        $this->assertStringContainsString('Второй', $rows[0]['to']);
        $this->assertStringStartsWith('paragraph', $rows[0]['to']);
    }

    public function testRemovedBlockIsReported(): void
    {
        $rows = (new RevisionDiff())->compare(
            ['content_json' => $this->blocks(['Первый', 'Второй'])],
            ['content_json' => $this->blocks(['Первый'])]
        );

        $this->assertCount(1, $rows);
        $this->assertSame('Блок 2', $rows[0]['label']);
        $this->assertSame('removed', $rows[0]['type']);
        $this->assertStringContainsString('Второй', $rows[0]['from']);
        $this->assertSame('', $rows[0]['to']);
    }

    public function testChangedBlockKeepsBothTexts(): void
    {
        $rows = (new RevisionDiff())->compare(
            ['content_json' => $this->blocks(['Старый текст'])],
            ['content_json' => $this->blocks(['Новый текст'])]
        );

        $this->assertCount(1, $rows);
        $this->assertSame('changed', $rows[0]['type']);
        $this->assertStringContainsString('Старый текст', $rows[0]['from']);
        $this->assertStringContainsString('Новый текст', $rows[0]['to']);
    }

    public function testBrokenJsonCountsAsEmptyContent(): void
    {
        $rows = (new RevisionDiff())->compare(
            ['content_json' => '{oops'],
            ['content_json' => $this->blocks(['Текст'])]
        );

        $this->assertCount(1, $rows);
        $this->assertSame('added', $rows[0]['type']);
    }

    public function testLongBlockTextIsTruncated(): void
    {
        $long = str_repeat('а', 500);
        $rows = (new RevisionDiff())->compare(
            ['content_json' => $this->blocks([''])],
            ['content_json' => $this->blocks([$long])]
        );

        $this->assertCount(1, $rows);
        $this->assertLessThanOrEqual(180, mb_strlen($rows[0]['to']));
    }
}
