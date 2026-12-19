<?php

declare(strict_types=1);

use App\Services\Cache\CacheInvalidator;
use PHPUnit\Framework\TestCase;

/**
 * Правила теговой инвалидации: что именно устаревает после комментария,
 * реакции и изменения термина.
 */
final class CacheInvalidatorTest extends TestCase
{
    public function testCommentInvalidatesPostHomeArchiveAndTerms(): void
    {
        $tags = CacheInvalidator::forComment(42, [
            ['id' => 5, 'taxonomy' => 'category', 'slug' => 'development'],
            ['id' => 9, 'taxonomy' => 'tag', 'slug' => 'php'],
        ]);

        $this->assertContains('listing:home', $tags);
        $this->assertContains('listing:archive', $tags);
        $this->assertContains('post:42', $tags);
        $this->assertContains('listing:categories', $tags);
        $this->assertContains('term:5', $tags);
        $this->assertContains('term:category:development', $tags);
        $this->assertContains('term:9', $tags);
        $this->assertContains('term:tag:php', $tags);
    }

    public function testCommentWithoutTermsSkipsTermTags(): void
    {
        $this->assertSame(
            ['listing:home', 'listing:archive', 'post:42'],
            CacheInvalidator::forComment(42)
        );
    }

    public function testCommentWithoutPostKeepsGlobalTags(): void
    {
        $this->assertSame(
            ['listing:home', 'listing:archive'],
            CacheInvalidator::forComment(null)
        );
        $this->assertSame(
            ['listing:home', 'listing:archive'],
            CacheInvalidator::forComment(0)
        );
    }

    public function testEmptyTermSlugIsIgnored(): void
    {
        $tags = CacheInvalidator::forComment(null, [
            ['id' => 0, 'taxonomy' => 'category', 'slug' => ''],
        ]);

        $this->assertSame(
            ['listing:home', 'listing:archive', 'listing:categories'],
            $tags
        );
    }

    public function testReactionInvalidatesPostAndLists(): void
    {
        $this->assertSame(
            ['listing:home', 'listing:archive', 'post:42'],
            CacheInvalidator::forReaction(42)
        );
        $this->assertSame(
            ['listing:home', 'listing:archive'],
            CacheInvalidator::forReaction(null)
        );
    }

    public function testDuplicateTermsProduceOneTag(): void
    {
        $tags = CacheInvalidator::forComment(null, [
            ['id' => 3, 'taxonomy' => 'category', 'slug' => 'news'],
            ['id' => 3, 'taxonomy' => 'category', 'slug' => 'news'],
        ]);

        $this->assertSame(1, count(array_keys($tags, 'term:3', true)));
        $this->assertSame(1, count(array_keys($tags, 'term:category:news', true)));
    }

    public function testTermInvalidationCoversOldAndNewSlug(): void
    {
        $tags = CacheInvalidator::forTerm('category', 7, 'news', 'blog');

        $this->assertSame([
            'listing:home',
            'listing:categories',
            'term:7',
            'term:category:news',
            'term:category:blog',
        ], $tags);
    }

    public function testTagTermInvalidatesArchive(): void
    {
        $tags = CacheInvalidator::forTerm('tag', 9, 'php');

        $this->assertSame([
            'listing:home',
            'listing:archive',
            'term:9',
            'term:tag:php',
        ], $tags);
    }

    public function testPostGroupInvalidatesAllTranslationPagesAndListings(): void
    {
        $tags = CacheInvalidator::forPostGroup([40, 41]);

        $this->assertContains('post:40', $tags);
        $this->assertContains('post:41', $tags);
        $this->assertContains('listing:home', $tags);
        $this->assertContains('listing:archive', $tags);
        $this->assertContains('listing:categories', $tags);
        $this->assertContains('listing:search', $tags);
        $this->assertSame(1, count(array_keys($tags, 'post:40', true)));
    }

    public function testTermGroupInvalidatesEveryTranslationAndSlug(): void
    {
        $tags = CacheInvalidator::forTermGroup('category', [
            ['id' => 1, 'slug' => 'news'],
            ['id' => 15, 'slug' => 'news'],
        ], 'old-news', 'news');

        $this->assertContains('term:1', $tags);
        $this->assertContains('term:15', $tags);
        $this->assertSame(1, count(array_keys($tags, 'term:category:news', true)));
        $this->assertContains('term:category:old-news', $tags);
        $this->assertContains('listing:home', $tags);
        $this->assertContains('listing:categories', $tags);
    }
}
