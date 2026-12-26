<?php

declare(strict_types=1);

use App\Models\Post;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

final class SlugTest extends TestCase
{
    public function testTransliteratesRussian(): void
    {
        $this->assertSame('privet-mir', Post::makeSlug('Привет, мир!'));
    }

    public function testCollapsesSpacesAndDashes(): void
    {
        $this->assertSame('mnogo-probelov', Post::makeSlug('  Много   пробелов  '));
        $this->assertSame('a-b', Post::makeSlug('a _ b'));
    }

    public function testEmptySourceGetsReadableFallback(): void
    {
        $slug = Post::makeSlug('!!!');

        $this->assertStringStartsWith('post-', $slug);
        $this->assertGreaterThan(5, strlen($slug));
    }

    public function testLengthIsLimitedForColumn(): void
    {
        $slug = Post::makeSlug(str_repeat('слово ', 100));

        $this->assertLessThanOrEqual(180, mb_strlen($slug));
    }

    public function testPreviewTokenIsStableAndShort(): void
    {
        $post = new Post(new MockDatabase());
        $first = $post->previewToken(42);

        $this->assertSame($first, $post->previewToken(42));
        $this->assertNotSame($first, $post->previewToken(43));
        $this->assertSame(32, strlen($first));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $first);
    }
}
