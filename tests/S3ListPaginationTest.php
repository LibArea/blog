<?php

declare(strict_types=1);

use App\Services\Backup\S3\S3Client;
use App\Services\Backup\S3Storage;
use PHPUnit\Framework\TestCase;

/**
 * Список S3 читается постранично. Ротация не должна принимать решение по
 * первой странице (до 1000 ключей), а сбой любой страницы должен оставлять
 * объекты нетронутыми.
 */
final class S3ListPaginationTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private string $dir = '';

    private int $port = 0;

    protected function setUp(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('Расширение cURL недоступно.');
        }

        $this->dir = sys_get_temp_dir() . '/s3-list-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        copy(dirname(__DIR__) . '/tests/Support/s3-list-router.php', $this->dir . '/router.php');
        file_put_contents($this->dir . '/mode.txt', 'ok');

        $this->startServer();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->dir);
        }
    }

    private function startServer(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $port = random_int(8900, 9800);
            $log = $this->dir . '/server.log';
            $process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $this->dir, $this->dir . '/router.php'],
                [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
                $pipes,
                $this->dir
            );
            if (!is_resource($process)) {
                continue;
            }
            for ($i = 0; $i < 50; $i++) {
                usleep(100000);
                $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
                if (is_resource($socket)) {
                    fclose($socket);
                    $this->server = $process;
                    $this->port = $port;

                    return;
                }
            }
            @proc_terminate($process);
            @proc_close($process);
        }

        $this->markTestSkipped('Не удалось запустить локальный HTTP-сервер для проверки S3.');
    }

    private function client(): S3Client
    {
        return new S3Client('http://127.0.0.1:' . $this->port, 'us-east-1', 'bucket', 'key', 'secret', 'snap');
    }

    public function testListReadsAllPagesAndIncludesNewestOnSecondPage(): void
    {
        $objects = $this->client()->list();

        $keys = array_map(static fn (array $o): string => $o['key'], $objects);
        $this->assertSame([
            'snap/backup-20260101-100000.tar.gz',
            'snap/backup-20260101-100100.tar.gz',
            'snap/backup-20260101-100200.tar.gz',
        ], $keys);

        // Самая новая копия — на второй странице, ротация её не удаляет.
        $newest = 'snap/backup-20260101-100200.tar.gz';
        $excess = S3Storage::excessKeys($objects, $newest, 2);
        $this->assertNotContains($newest, $excess);
        $this->assertSame(['snap/backup-20260101-100000.tar.gz'], $excess);
    }

    public function testSecondPageFailureAbortsListWithoutPartialResult(): void
    {
        file_put_contents($this->dir . '/mode.txt', 'fail-second');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('получить список объектов');

        $this->client()->list();
    }
}
