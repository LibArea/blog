<?php

declare(strict_types=1);

use App\Services\Security\SigningKey;
use PHPUnit\Framework\TestCase;

/**
 * Ключ подписи: чтение APP_KEY, файл в storage/keys, пересоздание битого
 * файла и громкий отказ, если записать ключ некуда.
 */
final class SigningKeyTest extends TestCase
{
    private string $dir = '';

    private string|false $originalKey = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/signing-key-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        $this->originalKey = getenv('APP_KEY');
        putenv('APP_KEY');
        SigningKey::useFile($this->dir . '/keys/app.key');
    }

    protected function tearDown(): void
    {
        if ($this->originalKey === false) {
            putenv('APP_KEY');
        } else {
            putenv('APP_KEY=' . $this->originalKey);
        }
        SigningKey::useFile(null);

        foreach (glob($this->dir . '/keys/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir . '/keys');
        @rmdir($this->dir);
    }

    public function testGeneratesKeyOnceAndReadsItBack(): void
    {
        $key = SigningKey::get();

        $this->assertSame(64, strlen($key));
        $this->assertFileExists($this->dir . '/keys/app.key');
        $this->assertSame($key, trim((string) file_get_contents($this->dir . '/keys/app.key')));
        $this->assertFalse(SigningKey::persistFailed());

        // Новый «процесс»: кэш в памяти сбрасываем, файл остаётся.
        SigningKey::useFile($this->dir . '/keys/app.key');
        $this->assertSame($key, SigningKey::get());
    }

    public function testBrokenFileIsReplaced(): void
    {
        mkdir($this->dir . '/keys', 0775, true);
        file_put_contents($this->dir . '/keys/app.key', 'short');

        SigningKey::useFile($this->dir . '/keys/app.key');
        $key = SigningKey::get();

        $this->assertSame(64, strlen($key));
        $this->assertSame($key, trim((string) file_get_contents($this->dir . '/keys/app.key')));
    }

    public function testEnvKeyWinsAndNoFileIsCreated(): void
    {
        $env = str_repeat('b', 32);
        putenv('APP_KEY=' . $env);
        SigningKey::useFile($this->dir . '/keys/app.key');

        $this->assertSame($env, SigningKey::get());
        $this->assertFileDoesNotExist($this->dir . '/keys/app.key');
    }

    public function testUnwritableLocationIsReportedNotSilent(): void
    {
        // Родитель пути — обычный файл, поэтому каталог keys создать нельзя.
        $blocker = $this->dir . '/blocker';
        file_put_contents($blocker, 'x');

        SigningKey::useFile($blocker . '/keys/app.key');
        $key = SigningKey::get();

        $this->assertSame(64, strlen($key), 'ключ всё равно выдаётся для текущего запроса');
        $this->assertTrue(SigningKey::persistFailed(), 'отказ записи должен быть виден');
    }
}
