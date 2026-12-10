<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/FakeRequest.php';

use App\Services\Admin\PostFormService;
use PHPUnit\Framework\TestCase;

final class PostFormServiceTest extends TestCase
{
    private function service(array $post): PostFormService
    {
        return new PostFormService(new FakeRequest($post), static fn (string $key): string => $key);
    }

    public function testEmptyContentGivesNull(): void
    {
        $this->assertNull($this->service(['content_json' => '   '])->contentJson());
    }

    public function testBrokenJsonGivesNull(): void
    {
        $this->assertNull($this->service(['content_json' => '{"blocks":'])->contentJson());
    }

    public function testJsonWithoutBlocksGivesNull(): void
    {
        $this->assertNull($this->service(['content_json' => '{"time":1}'])->contentJson());
    }

    public function testValidContentIsSanitized(): void
    {
        $json = (string) json_encode([
            'time' => 1,
            'version' => '2.31.7',
            'blocks' => [
                ['type' => 'paragraph', 'data' => ['text' => 'Текст']],
                ['type' => 'unknown-block', 'data' => ['text' => 'Мусор']],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $result = $this->service(['content_json' => $json])->contentJson();

        $this->assertIsString($result);
        $decoded = json_decode((string) $result, true);
        $this->assertIsArray($decoded);
        $this->assertCount(1, $decoded['blocks']);
        $this->assertSame('paragraph', $decoded['blocks'][0]['type']);
        $this->assertStringNotContainsString('unknown-block', (string) $result);
    }

    public function testContentWithScriptUrlIsRejected(): void
    {
        $json = (string) json_encode([
            'blocks' => [
                ['type' => 'image', 'data' => ['file' => ['url' => 'javascript:alert(1)']]],
            ],
        ]);

        $result = $this->service(['content_json' => $json])->contentJson();

        $this->assertNull($result);
    }

    public function testDraftHasNoPublicationDate(): void
    {
        $service = $this->service(['published_at' => '2030-01-01 10:00']);

        $this->assertNull($service->publishedAt('draft'));
    }

    public function testPublishedWithoutDatePublishesNow(): void
    {
        $service = $this->service(['published_at' => '']);

        $result = $service->publishedAt('published');

        $this->assertNotNull($result);
        $this->assertLessThanOrEqual(5, abs(time() - (int) strtotime((string) $result)));
    }

    public function testFutureDateIsKept(): void
    {
        $service = $this->service(['published_at' => '2030-01-02 10:30']);

        $this->assertSame('2030-01-02 10:30:00', $service->publishedAt('published'));
    }

    public function testInvalidDateFallsBackToNow(): void
    {
        $service = $this->service(['published_at' => 'не дата']);

        $result = $service->publishedAt('published');

        $this->assertNotNull($result);
        $this->assertLessThanOrEqual(5, abs(time() - (int) strtotime((string) $result)));
    }
}
