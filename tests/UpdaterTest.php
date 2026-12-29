<?php

declare(strict_types=1);

use App\Services\System\Updater;
use PHPUnit\Framework\TestCase;

/** Проверка ZIP-апдейтера на ранних (безопасных) отказах без базы. */
final class UpdaterTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mts-updater-test-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($this->root);
    }

    public function testMissingArchiveIsRejected(): void
    {
        $result = (new Updater($this->root))->update($this->root . '/missing.zip');

        self::assertFalse($result['ok']);
        self::assertStringContainsString('не найден', $result['error']);
    }

    public function testArchiveWithoutVersionIsRejected(): void
    {
        $zipPath = $this->makeZip(['sample/app/file.txt' => 'x']);
        $result = (new Updater($this->root))->update($zipPath);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('VERSION', $result['error']);
    }

    public function testDowngradeIsRejected(): void
    {
        $zipPath = $this->makeZip([
            'pkg/VERSION' => '0.0.1',
            'pkg/app/file.txt' => 'x',
        ]);
        $result = (new Updater($this->root))->update($zipPath);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('старше', $result['error']);
    }

    public function testFailedRollbackKeepsCopiesForManualRecovery(): void
    {
        $updates = $this->root . '/storage/updates';
        mkdir($updates . '/stage-test', 0775, true);
        mkdir($updates . '/rollback-test/app', 0775, true);
        file_put_contents($updates . '/stage-test/file.txt', 'stage');
        file_put_contents($updates . '/rollback-test/app/old.php', 'old');

        $method = new \ReflectionMethod(Updater::class, 'cleanupUpdateArtifacts');
        $method->setAccessible(true);
        $method->invoke(new Updater($this->root), $updates . '/stage-test', $updates . '/rollback-test', true);
        clearstatcache(true, $updates . '/stage-test');

        self::assertDirectoryDoesNotExist($updates . '/stage-test');
        self::assertFileExists($updates . '/rollback-test/app/old.php');
        self::assertSame('old', file_get_contents($updates . '/rollback-test/app/old.php'));

        $method->invoke(new Updater($this->root), $updates . '/stage-test', $updates . '/rollback-test', false);
        clearstatcache(true, $updates . '/rollback-test');
        self::assertDirectoryDoesNotExist($updates . '/rollback-test');
    }

    /** @param array<string, string> $entries */
    private function makeZip(array $entries): string
    {
        $path = $this->root . '/test-' . bin2hex(random_bytes(3)) . '.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }
}
