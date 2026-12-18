<?php

declare(strict_types=1);

use App\Services\Export\ContentImport;
use PHPUnit\Framework\TestCase;

/**
 * Импорт своего экспорта: проверки формата до обращения к базе.
 *
 * Ошибки формата возвращаются ключами перевода — их подставляет контроллер.
 */
final class ContentImportTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/content-import-' . bin2hex(random_bytes(4));
        mkdir($this->base, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->base . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->base);
    }

    public function testMissingFileIsRejected(): void
    {
        $result = (new ContentImport($this->base))->import($this->base . '/nope.json');

        $this->assertFalse($result['ok']);
        $this->assertSame('export.import_bad_file', $result['error']);
    }

    public function testBrokenJsonIsRejected(): void
    {
        $file = $this->write('broken.json', '{"meta":');

        $result = (new ContentImport($this->base))->import($file);

        $this->assertFalse($result['ok']);
        $this->assertSame('export.import_bad_json', $result['error']);
    }

    public function testForeignFormatIsRejected(): void
    {
        $file = $this->write('foreign.json', json_encode(['meta' => ['format' => 'wordpress-wxr']]));

        $result = (new ContentImport($this->base))->import($file);

        $this->assertFalse($result['ok']);
        $this->assertSame('export.import_wrong_format', $result['error']);
    }

    public function testNewerFormatVersionIsRejected(): void
    {
        $file = $this->write('newer.json', json_encode([
            'meta' => ['format' => ContentImport::FORMAT, 'format_version' => 3],
            'posts' => [],
        ]));

        $result = (new ContentImport($this->base))->import($file);

        $this->assertFalse($result['ok']);
        $this->assertSame('export.import_newer_format', $result['error']);
    }

    public function testEmptyExportIsRejected(): void
    {
        $file = $this->write('empty.json', json_encode([
            'meta' => ['format' => ContentImport::FORMAT, 'format_version' => 1],
            'posts' => [],
        ]));

        $result = (new ContentImport($this->base))->import($file);

        $this->assertFalse($result['ok']);
        $this->assertSame('export.import_empty', $result['error']);
    }

    public function testZipIsDetectedByExplicitFormatNotTmpName(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('Расширение zip недоступно.');
        }

        $json = (string) json_encode([
            'meta' => ['format' => ContentImport::FORMAT, 'format_version' => 1],
            'posts' => [],
        ]);

        $zipPath = $this->base . '/upload.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('export.json', $json);
        $zip->close();

        // Временный файл загрузки приходит без расширения.
        $tmp = $this->base . '/upload.tmp';
        copy($zipPath, $tmp);

        $wrong = (new ContentImport($this->base))->import($tmp);
        $this->assertFalse($wrong['ok']);
        $this->assertSame('export.import_bad_json', $wrong['error']);

        $right = (new ContentImport($this->base))->import($tmp, 0, 'zip');
        $this->assertFalse($right['ok']);
        $this->assertSame('export.import_empty', $right['error']);
    }

    public function testImportedVisibilityPreservesKnownModes(): void
    {
        foreach (['public', 'unlisted', 'members', 'private'] as $mode) {
            $resolved = ContentImport::importedVisibility(['visibility' => $mode]);

            $this->assertSame($mode, $resolved['visibility']);
            $this->assertNull($resolved['warning']);
        }
    }

    public function testImportedVisibilityDefaultsToPublicForOldExports(): void
    {
        $resolved = ContentImport::importedVisibility([]);

        $this->assertSame('public', $resolved['visibility']);
        $this->assertNull($resolved['warning']);
    }

    public function testPasswordVisibilityRequiresNewPasswordAndDraft(): void
    {
        $resolved = ContentImport::importedVisibility([
            'visibility' => 'password',
            'password_hash' => '$2y$10$abcdefghijklmnopqrstuuuuuuuuuuuuuuuuuuuuuuuuuuuuu',
        ]);

        $this->assertSame('password', $resolved['visibility']);
        $this->assertSame('export.import_password_draft', $resolved['warning']);
    }

    public function testUnknownVisibilityBecomesPrivateAndRequiresReview(): void
    {
        foreach (['secret', '', null, ['members']] as $raw) {
            $resolved = ContentImport::importedVisibility(['visibility' => $raw]);

            $this->assertSame('private', $resolved['visibility']);
            $this->assertSame('export.import_unknown_visibility', $resolved['warning']);
        }
    }

    private function write(string $name, string $content): string
    {
        $path = $this->base . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }
}
