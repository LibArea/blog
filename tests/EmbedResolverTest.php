<?php

declare(strict_types=1);

use App\Services\EditorJs\EmbedResolver;
use App\Services\Hooks\HookManager;
use PHPUnit\Framework\TestCase;

final class EmbedResolverTest extends TestCase
{
    private function resolver(?HookManager $hooks = null): EmbedResolver
    {
        return new EmbedResolver($hooks ?? new HookManager());
    }

    public function testResolvesYoutubeLinks(): void
    {
        foreach ([
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://youtu.be/dQw4w9WgXcQ?t=42',
            'https://www.youtube.com/shorts/dQw4w9WgXcQ',
            'https://www.youtube.com/live/dQw4w9WgXcQ',
            'https://www.youtube.com/watch?list=PL123&v=dQw4w9WgXcQ',
        ] as $url) {
            $embed = $this->resolver()->resolve($url);
            $this->assertNotNull($embed, $url);
            $this->assertSame('youtube', $embed['provider']);
            $this->assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', $embed['src']);
            $this->assertSame('YouTube', $embed['title']);
        }
    }

    public function testResolvesVkVideoLinks(): void
    {
        $resolver = $this->resolver();

        $embed = $resolver->resolve('https://vk.com/video-12345678_87654321');
        $this->assertNotNull($embed);
        $this->assertSame('vk', $embed['provider']);
        $this->assertSame('https://vk.com/video_ext.php?oid=-12345678&id=87654321&hd=2', $embed['src']);

        $embed = $resolver->resolve('https://vkvideo.ru/video-12345678_87654321');
        $this->assertNotNull($embed);
        $this->assertSame('https://vk.com/video_ext.php?oid=-12345678&id=87654321&hd=2', $embed['src']);

        $embed = $resolver->resolve('https://vk.com/video_ext.php?oid=-12345678&id=87654321&hash=abc');
        $this->assertNotNull($embed);
        $this->assertSame('vk', $embed['provider']);

        $embed = $resolver->resolve('https://vk.com/video?z=video-12345678_87654321');
        $this->assertNotNull($embed);
        $this->assertSame('https://vk.com/video_ext.php?oid=-12345678&id=87654321&hd=2', $embed['src']);
    }

    public function testResolvesRutubeAndTelegram(): void
    {
        $resolver = $this->resolver();
        $id = str_repeat('a', 32);

        $embed = $resolver->resolve('https://rutube.ru/video/' . $id . '/');
        $this->assertNotNull($embed);
        $this->assertSame('rutube', $embed['provider']);
        $this->assertSame('https://rutube.ru/play/embed/' . $id, $embed['src']);

        $embed = $resolver->resolve('https://t.me/some_channel/123');
        $this->assertNotNull($embed);
        $this->assertSame('telegram', $embed['provider']);
        $this->assertSame('https://t.me/some_channel/123?embed=1&mode=tme', $embed['src']);
        $this->assertSame('auto', $embed['ratio']);
    }

    public function testRejectsUnsupportedAndUnsafeUrls(): void
    {
        $resolver = $this->resolver();

        $this->assertNull($resolver->resolve('https://example.com/video/1'));
        $this->assertNull($resolver->resolve('javascript:alert(1)'));
        $this->assertNull($resolver->resolve('/relative/path'));
        $this->assertNull($resolver->resolve('https://youtu.be/"><script>'));
    }

    public function testRulesCanBeExtendedByFilter(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('embed.rules', static function (array $rules): array {
            $rules['vk']['patterns'][] = '~^https?://vk\.com/clip(?<oid>-?\d+)_(?<id>\d+)~i';
            $rules['example'] = [
                'title' => 'Example',
                'hosts' => ['https://player.example.com'],
                'patterns' => ['~^https?://example\.com/v/(?<id>\d+)$~i'],
                'iframe' => 'https://player.example.com/embed/{id}',
            ];

            return $rules;
        });

        $resolver = $this->resolver($hooks);

        $embed = $resolver->resolve('https://example.com/v/42');
        $this->assertNotNull($embed);
        $this->assertSame('example', $embed['provider']);
        $this->assertSame('https://player.example.com/embed/42', $embed['src']);
        $this->assertSame('16x9', $embed['ratio']);

        $embed = $resolver->resolve('https://vk.com/clip-123_456');
        $this->assertNotNull($embed);
        $this->assertSame('https://vk.com/video_ext.php?oid=-123&id=456&hd=2', $embed['src']);
    }

    public function testCspHostsIncludeConfiguredProviders(): void
    {
        $hosts = $this->resolver()->cspHosts();

        foreach (['https://www.youtube-nocookie.com', 'https://vk.com', 'https://rutube.ru', 'https://t.me'] as $host) {
            $this->assertContains($host, $hosts);
        }
    }
}
