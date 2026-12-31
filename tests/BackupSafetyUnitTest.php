<?php

declare(strict_types=1);

use App\Services\Backup\RestoreService;
use App\Services\System\WriteGate;
use PHPUnit\Framework\TestCase;

/** Ограничения размера SQL-пакетов и межпроцессный запрет записи. */
final class BackupSafetyUnitTest extends TestCase
{
    public function testSqlStatementsMustFitPacketLimit(): void
    {
        RestoreService::assertStatementsFit(['SELECT 1'], 16);
        $this->expectException(RuntimeException::class);
        RestoreService::assertStatementsFit(['SELECT 1', str_repeat('x', 20)], 16);
    }

    public function testRestoreEnvKeepsCurrentTargetDatabase(): void
    {
        $env = "APP_URL=https://example.com\r\nDB_HOST=oldhost\r\nDB_PORT=3307\r\nDB_NAME=olddb\r\nDB_USER=olduser\r\nDB_PASS=oldpass\r\n";
        $rewritten = RestoreService::rewriteEnvDatabase($env, [
            'DB_HOST' => 'newhost',
            'DB_PORT' => '3306',
            'DB_NAME' => 'newdb',
            'DB_USER' => 'newuser',
            'DB_PASS' => '0',
        ]);

        $this->assertStringContainsString("APP_URL=https://example.com\r\n", $rewritten);
        $this->assertStringContainsString("DB_HOST=newhost\r\n", $rewritten);
        $this->assertStringContainsString("DB_NAME=newdb\r\n", $rewritten);
        $this->assertStringContainsString("DB_PASS=0\r\n", $rewritten);
        $this->assertStringNotContainsString('olddb', $rewritten);
    }

    public function testWriteGateUpgradesSharedToExclusiveAndIsReentrant(): void
    {
        $root = sys_get_temp_dir() . '/mt-write-gate-' . bin2hex(random_bytes(4));
        mkdir($root . '/storage', 0775, true);
        try {
            $this->assertTrue(WriteGate::acquireShared($root));
            $this->assertTrue(WriteGate::acquireExclusive($root, 1));
            $this->assertTrue(WriteGate::acquireExclusive($root, 1));
            WriteGate::releaseExclusive();
            WriteGate::releaseExclusive();
            $this->assertFileExists($root . '/storage/.write-gate.lock');
            $this->assertTrue(WriteGate::acquireShared($root));
            WriteGate::releaseShared();
        } finally {
            WriteGate::releaseExclusive();
            WriteGate::releaseShared();
            @unlink($root . '/storage/.write-gate.lock');
            @rmdir($root . '/storage');
            @rmdir($root);
        }
    }
}
