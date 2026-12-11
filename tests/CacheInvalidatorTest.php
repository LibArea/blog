<?php

declare(strict_types=1);

use App\Services\Cache\CacheInvalidator;
use PHPUnit\Framework\TestCase;

/**
 * Правила инвалидации: что именно устаревает после комментария и реакции.
 */
final class CacheInvalidatorTest extends TestCase
{
    public function testCommentInvalidatesPostHomeArchiveAndTerms(): void
    {
        $paths = CacheInvalidator::forComment('vtoraya-zapis', [
            ['taxonomy' => 'category', 'slug' => 'development'],
            ['taxonomy' => 'tag', 'slug' => 'php'],
        ]);

        $this->assertContains('/', $paths);
        $this->assertContains('/archive', $paths);
        $this->assertContains('/vtoraya-zapis', $paths);
        $this->assertContains('/categories', $paths);
        $this->assertContains('/category/development', $paths);
        $this->assertContains('/tag/php', $paths);
    }

    public function testCommentWithoutTermsSkipsTermPages(): void
    {
        $paths = CacheInvalidator::forComment('vtoraya-zapis');

        $this->assertSame(['/', '/archive', '/vtoraya-zapis'], $paths);
    }

    public function testLeadingSlashIsNormalized(): void
    {
        $this->assertSame(
            CacheInvalidator::forComment('vtoraya-zapis'),
            CacheInvalidator::forComment('/vtoraya-zapis')
        );
    }

    public function testEmptySlugIsIgnored(): void
    {
        $paths = CacheInvalidator::forComment('');

        $this->assertSame(['/', '/archive'], $paths);
    }

    public function testReactionInvalidatesPostAndLists(): void
    {
        $paths = CacheInvalidator::forReaction('vtoraya-zapis');

        $this->assertSame(['/', '/archive', '/vtoraya-zapis'], $paths);
        $this->assertSame(['/', '/archive'], CacheInvalidator::forReaction(''));
    }

    public function testDuplicateTermsProduceOnePath(): void
    {
        $paths = CacheInvalidator::forComment('post', [
            ['taxonomy' => 'category', 'slug' => 'news'],
            ['taxonomy' => 'category', 'slug' => 'news'],
        ]);

        $this->assertSame(1, count(array_keys($paths, '/category/news', true)));
    }
}
