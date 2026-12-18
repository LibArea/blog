<?php

declare(strict_types=1);

use App\Services\Backup\RestoreService;
use PHPUnit\Framework\TestCase;

/**
 * Предполётная проверка архива перед автообновлением: RestoreService должен
 * уметь прочитать страховочный дамп до замены файлов.
 */
final class BackupPreflightTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/backup-preflight-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/storage/backups', 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    private function archive(string $base, bool $withDump = true): string
    {
        $tar = $this->root . '/storage/backups/' . $base . '.tar';
        $archive = new PharData($tar);
        if ($withDump) {
            $archive->addFromString('db.sql', "SET NAMES utf8mb4;\n");
        }
        $archive->addFromString('uploads/.keep', '');
        $archive->compress(Phar::GZ);
        unset($archive);
        @unlink($tar);

        return $base . '.tar.gz';
    }

    public function testValidBackupPassesPreflight(): void
    {
        $name = $this->archive('backup-20260101-100000');

        $this->assertNull((new RestoreService($this->root))->preflight($name));
    }

    public function testMissingBackupIsRejected(): void
    {
        $error = (new RestoreService($this->root))->preflight('backup-missing.tar.gz');

        $this->assertNotNull($error);
        $this->assertStringContainsString('не найден', (string) $error);
    }

    public function testBackupWithoutDumpIsRejected(): void
    {
        $name = $this->archive('backup-20260101-100001', false);

        $error = (new RestoreService($this->root))->preflight($name);

        $this->assertNotNull($error);
        $this->assertStringContainsString('db.sql', (string) $error);
    }

    public function testOversizedDumpIsRejectedBeforeRestore(): void
    {
        $base = 'backup-20260101-100002';
        $tar = $this->root . '/storage/backups/' . $base . '.tar';
        $archive = new PharData($tar);
        $archive->addFromString('db.sql', str_repeat('a', 33_554_433));
        $archive->compress(Phar::GZ);
        unset($archive);
        @unlink($tar);

        $error = (new RestoreService($this->root))->preflight($base . '.tar.gz');

        $this->assertNotNull($error);
        $this->assertStringContainsString('32 МБ', (string) $error);
    }
}
