<?php

declare(strict_types=1);

use App\Services\Seo\ListingSeo;
use PHPUnit\Framework\TestCase;

/**
 * Заголовки и описания для страниц-списков: своё описание термина важнее шаблона,
 * длинные тексты обрезаются, страницы пагинации не дублируются.
 */
final class ListingSeoTest extends TestCase
{
    public function testOwnTermDescriptionWins(): void
    {
        $seo = ListingSeo::category(['name' => 'Разработка', 'description' => 'О веб-разработке'], 5);

        $this->assertSame('О веб-разработке', $seo['description']);
        $this->assertSame('Разработка — категория', $seo['title']);
    }

    public function testFallbackDescriptionUsesNameAndCount(): void
    {
        $seo = ListingSeo::category(['name' => 'Разработка', 'description' => ''], 7);

        $this->assertSame('Разработка — категория', $seo['title']);
        $this->assertStringContainsString('Разработка', $seo['description']);
        $this->assertStringContainsString('7', $seo['description']);
    }

    public function testPageNumberMakesTitleAndDescriptionUnique(): void
    {
        $first = ListingSeo::category(['name' => 'Разработка', 'description' => 'О веб-разработке'], 30, 1);
        $second = ListingSeo::category(['name' => 'Разработка', 'description' => 'О веб-разработке'], 30, 2);

        $this->assertNotSame($first['title'], $second['title']);
        $this->assertNotSame($first['description'], $second['description']);
        $this->assertStringContainsString('2', $second['title']);
        $this->assertStringContainsString('2', $second['description']);
    }

    public function testArchiveDescriptionsAreOwn(): void
    {
        $archive = ListingSeo::archive(12);
        $month = ListingSeo::archiveMonth(2026, 12, 3);

        $this->assertStringContainsString('12', $archive['description']);
        $this->assertStringContainsString('12.2026', $month['title']);
        $this->assertStringContainsString('3', $month['description']);
    }

    public function testShortenKeepsShortText(): void
    {
        $this->assertSame('Короткий текст', ListingSeo::shorten('Короткий текст', 160));
    }

    public function testShortenCutsOnWordBoundary(): void
    {
        $long = str_repeat('слово ', 60);
        $short = ListingSeo::shorten($long, 50);

        $this->assertLessThanOrEqual(51, mb_strlen($short));
        $this->assertStringEndsWith('…', $short);
        $this->assertStringNotContainsString('  ', $short);
        $this->assertSame(trim($short, '…'), rtrim(trim($short, '…')));
    }

    public function testCategoriesListingHasOwnDescription(): void
    {
        $seo = ListingSeo::categories(4);

        $this->assertStringContainsString('4', $seo['description']);
        $this->assertNotSame('', $seo['title']);
    }

    public function testSeoFieldsOverrideTermData(): void
    {
        $seo = ListingSeo::category([
            'name' => 'Разработка',
            'description' => 'О веб-разработке',
            'seo_title' => 'Разработка на PHP: статьи и заметки',
            'seo_description' => 'Пишем про PHP, HLEB2 и вёрстку без лишних зависимостей.',
        ], 12);

        $this->assertSame('Разработка на PHP: статьи и заметки', $seo['title']);
        $this->assertSame('Пишем про PHP, HLEB2 и вёрстку без лишних зависимостей.', $seo['description']);
    }

    public function testSeoDescriptionOnlyKeepsGeneratedTitle(): void
    {
        $seo = ListingSeo::category([
            'name' => 'Разработка',
            'description' => '',
            'seo_title' => '',
            'seo_description' => 'Материалы про разработку.',
        ], 3);

        $this->assertSame('Разработка — категория', $seo['title']);
        $this->assertSame('Материалы про разработку.', $seo['description']);
    }

    public function testLongSeoDescriptionIsShortened(): void
    {
        $seo = ListingSeo::category([
            'name' => 'Разработка',
            'description' => '',
            'seo_title' => '',
            'seo_description' => str_repeat('очень длинное описание ', 20),
        ], 1);

        $this->assertLessThanOrEqual(ListingSeo::MAX_DESCRIPTION + 1, mb_strlen($seo['description']));
        $this->assertStringEndsWith('…', $seo['description']);
    }

    public function testEmptyCategoryIsNoindex(): void
    {
        $seo = ListingSeo::category(['name' => 'Пустая', 'description' => ''], 0);

        $this->assertSame(ListingSeo::NOINDEX, $seo['robots']);
    }

    public function testFilledCategoryIsIndexable(): void
    {
        $seo = ListingSeo::category(['name' => 'Разработка', 'description' => ''], 5);

        $this->assertNull($seo['robots']);
    }
}
