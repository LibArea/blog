<?php

declare(strict_types=1);

use App\Services\Filesystem\DirectoryMove;
use PHPUnit\Framework\TestCase;

/**
 * Перенос распакованного каталога: на Windows rename сразу после распаковки
 * ZIP падает с «Отказано в доступе», поэтому проверяем и обходной путь.
 */
final class DirectoryMoveTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/dirmove-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/source/assets', 0775, true);
        file_put_contents($this->base . '/source/manifest.json', '{"name":"x"}');
        file_put_contents($this->base . '/source/assets/app.js', 'console.log(1);');
    }

    protected function tearDown(): void
    {
        $this->remove($this->base);
    }

    public function testMovesDirectoryWithNestedFiles(): void
    {
        $target = $this->base . '/target';

        $this->assertTrue(DirectoryMove::to($this->base . '/source', $target));

        $this->assertFileExists($target . '/manifest.json');
        $this->assertFileExists($target . '/assets/app.js');
        $this->assertDirectoryDoesNotExist($this->base . '/source');
    }

    public function testRefusesExistingTarget(): void
    {
        mkdir($this->base . '/target', 0775, true);
        file_put_contents($this->base . '/target/keep.txt', 'keep');

        $this->assertFalse(DirectoryMove::to($this->base . '/source', $this->base . '/target'));
        $this->assertFileExists($this->base . '/target/keep.txt');
        $this->assertFileExists($this->base . '/source/manifest.json');
    }

    public function testRefusesMissingSource(): void
    {
        $this->assertFalse(DirectoryMove::to($this->base . '/nope', $this->base . '/target'));
    }

    private function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}
