<?php

declare(strict_types=1);

use App\Services\Images\ImageProcessor;
use PHPUnit\Framework\TestCase;

/**
 * deleteFiles принимает путь из БД и обязан удалять только файлы внутри
 * public/uploads (защита от path traversal).
 */
final class ImageDeleteFilesTest extends TestCase
{
    private string $publicDir;
    private string $uploadsDir;

    protected function setUp(): void
    {
        // HLEB_PUBLIC_DIR не определён в юнит-тестах, берётся реальный public/ проекта.
        $this->publicDir = dirname(__DIR__) . '/public';
        $this->uploadsDir = $this->publicDir . '/uploads';
    }

    public function testDeletesVariantsInsideUploads(): void
    {
        $rel = 'uploads/test-' . bin2hex(random_bytes(4));
        $dir = $this->publicDir . '/' . $rel;
        mkdir($dir, 0775, true);

        $main = $dir . '/photo.webp';
        $variant = $dir . '/photo-480.webp';
        file_put_contents($main, 'x');
        file_put_contents($variant, 'x');

        try {
            ImageProcessor::deleteFiles($rel . '/photo.webp');

            $this->assertFileDoesNotExist($main);
            $this->assertFileDoesNotExist($variant);
        } finally {
            @unlink($main);
            @unlink($variant);
            @rmdir($dir);
        }
    }

    public function testRefusesTraversalOutsideUploads(): void
    {
        $name = 'security-test-' . bin2hex(random_bytes(4)) . '.txt';
        $outside = dirname(__DIR__) . '/' . $name;
        file_put_contents($outside, 'keep me');

        try {
            // Из public/ «вверх» к файлу в корне проекта — удалять нельзя.
            ImageProcessor::deleteFiles('../' . $name);

            $this->assertFileExists($outside, 'deleteFiles не должен выходить за public/uploads');
        } finally {
            @unlink($outside);
        }
    }
}
