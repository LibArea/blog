<?php

declare(strict_types=1);

use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Services\System\Updater;
use App\Services\System\WriteGate;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/Support/TestClient.php';

/**
 * Безопасность бэкапа/восстановления, отката схемы и запрета записи на снимке.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class BackupSafetyIntegrationTest extends TestCase
{
    private static ?TestApp $app = null;
    private static string $skip = '';

    /** @var array<string, string|false> */
    private array $envBackup = [];

    public static function setUpBeforeClass(): void
    {
        $env = TestApp::databaseEnv();
        if (!TestApp::databaseAvailable($env)) {
            self::$skip = 'MySQL недоступен — интеграционные тесты пропущены.';

            return;
        }
        try {
            self::$app = TestApp::create();
        } catch (Throwable $e) {
            self::$skip = 'Не удалось подготовить тестовый стенд: ' . $e->getMessage();
            self::$app?->stop();
            self::$app = null;
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$app?->stop();
        self::$app = null;
    }

    protected function setUp(): void
    {
        if (self::$app === null) {
            $reason = self::$skip !== '' ? self::$skip : 'Тестовый стенд не создан.';
            str_starts_with($reason, 'Не удалось подготовить')
                ? $this->fail($reason)
                : $this->markTestSkipped($reason);
        }

        $env = TestApp::databaseEnv();
        $mapped = [
            'DB_HOST' => $env['DB_HOST'],
            'DB_PORT' => $env['DB_PORT'],
            'DB_USER' => $env['DB_USER'],
            'DB_PASS' => $env['DB_PASS'],
            'DB_NAME' => self::$app->db,
        ];
        foreach ($mapped as $key => $value) {
            $this->envBackup[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testWriteGateBlocksHttpWritesDuringExclusiveLock(): void
    {
        $client = self::$app->client();
        $login = $client->get('/login');
        $csrf = $client->csrf($login['body']);

        self::assertTrue(WriteGate::acquireExclusive(self::$app->dir, 2));
        try {
            $blocked = $client->post('/login', [
                'csrf' => $csrf,
                'email' => 'blocked@example.com',
                'password' => 'wrong-password',
            ], false);
            self::assertSame(503, $blocked['status']);
        } finally {
            WriteGate::releaseExclusive();
        }

        $normal = $client->get('/login');
        self::assertSame(200, $normal['status']);
    }

    public function testBackupAndRestoreKeepLargeRows(): void
    {
        $pdo = self::$app->pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS `backup_packet_probe` (`id` int NOT NULL AUTO_INCREMENT, `body` MEDIUMTEXT NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('DELETE FROM `backup_packet_probe`');
        $body = str_repeat('x', 204800);
        $stmt = $pdo->prepare('INSERT INTO `backup_packet_probe` (`body`) VALUES (?)');
        for ($i = 0; $i < 30; $i++) {
            $stmt->execute([$body]);
        }

        $backup = (new BackupService(self::$app->dir))->create(9999);
        self::assertTrue($backup['ok'], (string) ($backup['error'] ?? ''));
        $path = (string) $backup['path'];

        try {
            $pdo->exec('DELETE FROM `backup_packet_probe`');
            $restore = (new RestoreService(self::$app->dir))->restore(basename($path), false, false, true, false, false);
            self::assertTrue($restore['ok'], (string) ($restore['error'] ?? ''));
            self::assertSame(30, (int) $pdo->query('SELECT COUNT(*) FROM `backup_packet_probe`')->fetchColumn());
            self::assertSame(204800, (int) $pdo->query('SELECT MAX(CHAR_LENGTH(`body`)) FROM `backup_packet_probe`')->fetchColumn());
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS `backup_packet_probe`');
            @unlink($path);
        }
    }

    public function testUpdaterRollbackRemovesTablesCreatedByUpdate(): void
    {
        $pdo = self::$app->pdo();
        $tablesBefore = array_map(
            'strval',
            (array) $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN)
        );
        $backup = (new BackupService(self::$app->dir))->create(9999);
        self::assertTrue($backup['ok'], (string) ($backup['error'] ?? ''));
        $path = (string) $backup['path'];
        $pdo->exec('CREATE TABLE `update_extra_probe` (`id` int NOT NULL PRIMARY KEY) ENGINE=InnoDB');

        try {
            $method = new ReflectionMethod(Updater::class, 'rollbackDatabase');
            $method->setAccessible(true);
            $ok = (bool) $method->invoke(new Updater(self::$app->dir), basename($path), $tablesBefore);
            self::assertTrue($ok);
            self::assertFalse((bool) $pdo->query("SHOW TABLES LIKE 'update_extra_probe'")->fetchColumn());
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS `update_extra_probe`');
            @unlink($path);
        }
    }
}
