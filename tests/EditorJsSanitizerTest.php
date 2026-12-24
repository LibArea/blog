<?php

declare(strict_types=1);

use App\Services\Content\EditorJsSanitizer;
use App\Services\Hooks\HookManager;
use PHPUnit\Framework\TestCase;

final class EditorJsSanitizerTest extends TestCase
{
    private function json(array $blocks): string
    {
        return (string) json_encode(['time' => 0, 'blocks' => $blocks], JSON_UNESCAPED_UNICODE);
    }

    private function decode(?string $json): array
    {
        $this->assertNotNull($json);
        $data = json_decode((string) $json, true);
        $this->assertIsArray($data);

        return $data;
    }

    public function testKeepsKnownBlocks(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'paragraph', 'data' => ['text' => 'Привет']],
            ['type' => 'header', 'data' => ['text' => 'Заголовок', 'level' => 3]],
        ])));

        $this->assertCount(2, $out['blocks']);
        $this->assertSame('paragraph', $out['blocks'][0]['type']);
        $this->assertSame(3, $out['blocks'][1]['data']['level']);
    }

    public function testDropsEmptyTextBlocks(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'paragraph', 'data' => ['text' => 'Текст']],
            ['type' => 'paragraph', 'data' => ['text' => '   ']],
            ['type' => 'paragraph', 'data' => []],
            ['type' => 'header', 'data' => ['text' => '', 'level' => 2]],
            ['type' => 'delimiter', 'data' => []],
        ])));

        $this->assertCount(2, $out['blocks']);
        $this->assertSame('paragraph', $out['blocks'][0]['type']);
        $this->assertSame('delimiter', $out['blocks'][1]['type']);
    }

    public function testReturnsNullWhenOnlyEmptyBlocksLeft(): void
    {
        $this->assertNull((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'paragraph', 'data' => ['text' => '']],
            ['type' => 'header', 'data' => ['text' => '  ', 'level' => 2]],
        ])));
    }

    public function testDropsUnknownBlockTypes(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'raw', 'data' => ['html' => '<script>alert(1)</script>']],
            ['type' => 'paragraph', 'data' => ['text' => 'ok']],
        ])));

        $this->assertCount(1, $out['blocks']);
        $this->assertSame('paragraph', $out['blocks'][0]['type']);
    }

    public function testPluginBlockIsKeptWhenFilterCleansIt(): void
    {
        $hooks = new HookManager();
        $hooks->addFilter('editor.block.data', static function ($clean, string $type, array $data): ?array {
            if ($type !== 'portfolio') {
                return $clean;
            }

            $album = (int) ($data['album'] ?? 0);

            return $album > 0 ? ['album' => $album] : null;
        });

        $out = $this->decode((new EditorJsSanitizer($hooks))->sanitize($this->json([
            ['type' => 'portfolio', 'data' => ['album' => '5', 'evil' => '<script>']],
            ['type' => 'portfolio', 'data' => ['album' => 0]],
        ])));

        $this->assertCount(1, $out['blocks']);
        $this->assertSame('portfolio', $out['blocks'][0]['type']);
        $this->assertSame(['album' => 5], $out['blocks'][0]['data'], 'чужие поля не сохраняются');
    }

    public function testRejectsJavascriptUrls(): void
    {
        $this->assertNull((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'image', 'data' => ['file' => ['url' => 'javascript:alert(1)']]],
        ])));

        $this->assertNull((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'linkTool', 'data' => ['link' => 'javascript:alert(1)']],
        ])));
    }

    public function testKeepsRelativeAndHttpsUrls(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'image', 'data' => ['file' => ['url' => '/uploads/2026/12/a.webp'], 'caption' => 'Подпись']],
            ['type' => 'image', 'data' => ['file' => ['url' => 'https://example.com/b.jpg']]],
        ])));

        $this->assertCount(2, $out['blocks']);
        $this->assertSame('/uploads/2026/12/a.webp', $out['blocks'][0]['data']['file']['url']);
    }

    public function testKeepsImageFlags(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'image', 'data' => [
                'file' => ['url' => '/uploads/posts/2026/12/a.webp'],
                'stretched' => true,
                'withBorder' => false,
            ]],
        ])));

        $this->assertTrue($out['blocks'][0]['data']['stretched']);
        $this->assertArrayNotHasKey('withBorder', $out['blocks'][0]['data']);
    }

    public function testDropsImageWithoutUrl(): void
    {
        $this->assertNull((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'image', 'data' => ['caption' => 'без ссылки']],
        ])));
    }

    public function testLimitsGallerySize(): void
    {
        $images = [];
        for ($i = 0; $i < 40; $i++) {
            $images[] = ['url' => '/uploads/a' . $i . '.webp', 'alt' => ''];
        }

        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'gallery', 'data' => ['images' => $images]],
        ])));

        $this->assertCount(24, $out['blocks'][0]['data']['images']);
    }

    public function testStripsControlCharacters(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'paragraph', 'data' => ['text' => "Тест\x00\x08 текст"]],
        ])));

        $this->assertSame('Тест текст', $out['blocks'][0]['data']['text']);
    }

    public function testRejectsBrokenJson(): void
    {
        $sanitizer = new EditorJsSanitizer();

        $this->assertNull($sanitizer->sanitize('{не json'));
        $this->assertNull($sanitizer->sanitize('{"time":0}'));
        $this->assertNull($sanitizer->sanitize($this->json([])));
        $this->assertNull($sanitizer->sanitize(''));
    }

    public function testSanitizesPostLinkCard(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'postLink', 'data' => [
                'post_id' => '7',
                'url' => '/interesting-post',
                'title' => 'Интересная статья',
                'excerpt' => 'Короткий анонс',
                'image' => '/uploads/cover-640.webp',
                'evil' => '<script>alert(1)</script>',
            ]],
            ['type' => 'postLink', 'data' => ['post_id' => 0, 'url' => '/x', 'title' => 'Без id']],
            ['type' => 'postLink', 'data' => ['post_id' => 5, 'url' => 'javascript:alert(1)', 'title' => 'Плохая ссылка']],
        ])));

        $this->assertCount(1, $out['blocks']);
        $this->assertSame('postLink', $out['blocks'][0]['type']);
        $this->assertSame([
            'post_id' => 7,
            'url' => '/interesting-post',
            'title' => 'Интересная статья',
            'excerpt' => 'Короткий анонс',
            'image' => '/uploads/cover-640.webp',
        ], $out['blocks'][0]['data']);
    }

    public function testDropsBlocksWithEmptyContainers(): void
    {
        $this->assertNull((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'list', 'data' => ['items' => []]],
            ['type' => 'checklist', 'data' => ['items' => []]],
            ['type' => 'table', 'data' => ['content' => []]],
        ])));
    }

    public function testNormalizesNbspEntity(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'paragraph', 'data' => ['text' => 'Первый&nbsp;второй']],
        ])));

        $text = $out['blocks'][0]['data']['text'];
        $this->assertStringNotContainsString('&nbsp;', $text);
        $this->assertStringContainsString("\u{00A0}", $text);
    }

    public function testKeepsCodeLanguageAndDropsInvalid(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'code', 'data' => ['code' => 'echo 1;', 'language' => 'PHP']],
            ['type' => 'code', 'data' => ['code' => 'echo 2;', 'language' => '"><script>']],
        ])));

        $this->assertSame('php', $out['blocks'][0]['data']['language']);
        $this->assertArrayNotHasKey('language', $out['blocks'][1]['data']);
    }

    public function testKeepsSupportedEmbedAndStoresOnlyUrl(): void
    {
        $out = $this->decode((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'embed', 'data' => ['url' => 'https://vk.com/video-1_2', 'src' => 'https://evil.example/x']],
        ])));

        $this->assertSame('embed', $out['blocks'][0]['type']);
        $this->assertSame(['url' => 'https://vk.com/video-1_2'], $out['blocks'][0]['data']);
    }

    public function testDropsUnsupportedEmbed(): void
    {
        $this->assertNull((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'embed', 'data' => ['url' => 'https://example.com/video']],
        ])));
        $this->assertNull((new EditorJsSanitizer())->sanitize($this->json([
            ['type' => 'embed', 'data' => ['url' => 'javascript:alert(1)']],
        ])));
    }
}
