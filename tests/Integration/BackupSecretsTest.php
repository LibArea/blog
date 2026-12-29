<?php

declare(strict_types=1);

use App\Models\Db;
use App\Models\Settings;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';
require_once __DIR__ . '/../Support/FakeStatement.php';
require_once __DIR__ . '/../Support/MockDatabase.php';

/**
 * .env не должен попадать в архив бэкапа по умолчанию (только с явной опцией
 * $includeEnv). installed.lock, наоборот, входит в архив всегда: без него
 * восстановленный сайт уходит на мастер установки. Тесты пропускаются, если
 * MySQL недоступен.
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class BackupSecretsTest extends TestCase
{
    private static ?TestApp $app = null;
    private static string $skip = '';

    /** Оригинальные значения окружения, чтобы восстановить после теста. */
    private static array $originalEnv = [];

    public static function setUpBeforeClass(): void
    {
        $env = TestApp::databaseEnv();

        if (!TestApp::databaseAvailable($env)) {
            self::$skip = 'MySQL недоступен — тест бэкапа пропущен.';

            return;
        }

        try {
            self::$app = TestApp::create();
        } catch (Throwable $e) {
            self::$skip = 'Не удалось подготовить тестовый стенд: ' . $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::restoreEnv();
        self::$app?->stop();
        self::$app = null;
    }

    protected function setUp(): void
    {
        if (self::$app === null) {
            $reason = self::$skip !== '' ? self::$skip : 'Тестовый стенд не создан.';

            // Пропускаем штатные случаи; сбой подготовки стенда — ошибка CI.
            if (!str_starts_with($reason, 'Не удалось подготовить тестовый стенд')) {
                $this->markTestSkipped($reason);
            }

            $this->fail($reason);
        }
    }

    protected function tearDown(): void
    {
        self::restoreEnv();
    }

    public function testBackupExcludesEnvAndIncludesInstalledLockByDefault(): void
    {
        $root = $this->prepareRoot();

        $result = (new BackupService($root))->create(keep: 7);
        $this->assertTrue($result['ok'], $result['error'] ?? '');

        $names = self::archiveNames($result['path']);
        $this->assertContains('db.sql', $names, 'В архиве должен быть дамп базы.');
        $this->assertNotContains('.env', $names, 'Файл .env не должен попадать в бэкап.');
        $this->assertContains('installed.lock', $names, 'installed.lock должен входить в бэкап всегда.');

        self::cleanup($root, $result['path']);
    }

    public function testBackupIncludesEnvWhenRequested(): void
    {
        $root = $this->prepareRoot();

        $result = (new BackupService($root))->create(keep: 7, includeEnv: true);
        $this->assertTrue($result['ok'], $result['error'] ?? '');

        $names = self::archiveNames($result['path']);
        $this->assertContains('.env', $names, 'При includeEnv=true .env должен войти в архив.');
        $this->assertContains('installed.lock', $names, 'При includeEnv=true installed.lock должен войти в архив.');

        self::cleanup($root, $result['path']);
    }

    /** Отклонённый дамп не меняет схему, настройки и не создаёт страховочных копий. */
    public function testRejectedDumpDoesNotChangeSchemaOrCreateBackups(): void
    {
        $root = $this->prepareRoot();
        $tarPath = $root . '/storage/backups/backup-rejected.tar';
        $archive = new PharData($tarPath);
        $archive->addFromString('db.sql', "SET NAMES utf8mb4;\n");
        $archive->addFromString('installed.lock', 'installed');
        $archive->compress(Phar::GZ);
        unset($archive);
        @unlink($tarPath);
        $gzPath = $root . '/storage/backups/backup-rejected.tar.gz';

        $pdo = self::$app->pdo();
        $beforeName = (string) $pdo->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'site.name'"
        )->fetchColumn();
        $beforeTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

        try {
            $result = (new RestoreService($root))->restore('backup-rejected.tar.gz', false, false, true);

            $this->assertFalse($result['ok']);
            $this->assertStringContainsString('Дамп отклонён', (string) ($result['error'] ?? ''));
            $this->assertSame(
                $beforeName,
                (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'site.name'")->fetchColumn()
            );
            $this->assertSame($beforeTables, $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame([$gzPath], glob($root . '/storage/backups/backup-*.tar.gz') ?: []);
            $this->assertSame([], glob($root . '/storage/backups/.restore-*') ?: []);
        } finally {
            self::cleanup($root, $gzPath);
        }
    }

    /** Восстановление после частичного сбоя возвращает таблицы и парсер ngram. */
    public function testBackupAndRestoreKeepTablesAndNgramParser(): void
    {
        $root = $this->prepareRoot();

        $result = (new BackupService($root))->create(keep: 7);
        $this->assertTrue($result['ok'], $result['error'] ?? '');

        $archive = new PharData($result['path']);
        $dumpSize = $archive['db.sql']->getSize();
        unset($archive);
        $this->assertGreaterThan(0, $dumpSize);

        $pdo = self::$app->pdo();
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $isMariaDb = stripos($version, 'mariadb') !== false;

        // Частичный сбой: таблицы уже нет, восстановление должно создать её из дампа.
        $pdo->exec('DROP TABLE menu_items');

        $restore = (new RestoreService($root))->restore($result['path'], false, false, false);
        $this->assertTrue($restore['ok'], $restore['error'] ?? '');

        $exists = $pdo->query("SHOW TABLES LIKE 'menu_items'")->fetchColumn();
        $this->assertNotFalse($exists, 'Таблица menu_items должна вернуться из дампа.');

        if (!$isMariaDb) {
            $create = $pdo->query('SHOW CREATE TABLE entries')->fetch(PDO::FETCH_NUM);
            $this->assertStringContainsString('WITH PARSER `ngram`', (string) $create[1]);
        }

        self::cleanup($root, $result['path']);
    }

    /**
     * Сбой S3 не должен приводить к потере только что созданного локального
     * архива: второй бэкап при keep=1 остаётся на диске и доступен для повтора.
     */
    public function testLocalBackupSurvivesS3FailureAndCanBeResent(): void
    {
        $root = $this->prepareRoot();
        $app = self::$app;
        \assert($app !== null);
        $settings = [];
        foreach ($app->pdo()->query('SELECT setting_key, setting_value FROM settings')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settings[(string) $row['setting_key']] = (string) $row['setting_value'];
        }
        $settings = array_merge($settings, [
            'backup.s3_enabled' => '1',
            'backup.s3_endpoint' => 'http://127.0.0.1:1',
            'backup.s3_region' => 'us-east-1',
            'backup.s3_bucket' => 'test-bucket',
            'backup.s3_prefix' => '',
            'backup.s3_access_key' => 'test-access',
            'backup.s3_secret_key' => 'test-secret',
            'backup.s3_keep' => '1',
        ]);
        $rows = [];
        foreach ($settings as $key => $value) {
            $rows[] = ['setting_key' => $key, 'setting_value' => $value];
        }
        Db::setAdapter(new MockDatabase(['SELECT `setting_key`' => $rows]));
        Settings::clearCache();

        $first = null;
        $second = null;
        try {
            $service = new BackupService($root);
            $first = $service->create(keep: 1);
            $this->assertTrue($first['ok'], $first['error'] ?? '');
            $this->assertTrue($first['s3_attempted'] ?? false);
            $this->assertFalse($first['s3_ok'] ?? true);
            $this->assertNotEmpty($first['s3_error'] ?? '');

            $second = $service->create(keep: 1);
            $this->assertTrue($second['ok'], $second['error'] ?? '');
            $this->assertTrue($second['s3_attempted'] ?? false);
            $this->assertFalse($second['s3_ok'] ?? true);
            $this->assertNull($second['s3_uploaded'] ?? null);
            $this->assertNotEmpty($second['s3_error'] ?? '');
            $this->assertFileExists($second['path'], 'Новый локальный архив не должен удаляться при сбое S3.');

            $local = glob($root . '/storage/backups/backup-*.tar.gz') ?: [];
            $this->assertCount(1, $local);
            $this->assertSame(basename($second['path']), basename($local[0]));

            $retry = $service->uploadToS3(basename($second['path']));
            $this->assertFalse($retry['ok']);
            $this->assertNotEmpty($retry['error'] ?? '');
            $this->assertFileExists($second['path']);
        } finally {
            Db::setAdapter(null);
            Settings::clearCache();

            self::cleanup($root, (string) ($second['path'] ?? $first['path'] ?? ''));
        }
    }

    /**
     * Отдельный корень на каждый тест: одинаковые имена архивов в одном процессе
     * ловятся кэшем Phar, поэтому пути должны различаться.
     */
    private function prepareRoot(): string
    {
        $app = self::$app;
        \assert($app !== null);

        foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME'] as $key) {
            $current = getenv($key);
            self::$originalEnv[$key] = $current === false ? null : $current;
        }

        $env = TestApp::databaseEnv();
        putenv('DB_HOST=' . $env['DB_HOST']);
        putenv('DB_PORT=' . $env['DB_PORT']);
        putenv('DB_USER=' . $env['DB_USER']);
        putenv('DB_PASS=' . $env['DB_PASS']);
        putenv('DB_NAME=' . $app->db);

        $root = $app->dir . '/backup-root-' . bin2hex(random_bytes(4));
        mkdir($root . '/storage/backups', 0775, true);
        mkdir($root . '/public/uploads', 0775, true);

        file_put_contents($root . '/.env', "DB_PASS=secret\nAPP_KEY=secretkey\n");
        file_put_contents($root . '/storage/installed.lock', 'installed');

        return $root;
    }

    /** @return list<string> */
    private static function archiveNames(string $path): array
    {
        $archive = new PharData($path);
        $names = [];
        foreach (new RecursiveIteratorIterator($archive) as $entry) {
            $names[] = $entry->getFilename();
        }
        unset($archive);

        return $names;
    }

    private static function cleanup(string $root, string $archivePath): void
    {
        @unlink($archivePath);

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($root);
    }

    private static function restoreEnv(): void
    {
        foreach (self::$originalEnv as $key => $value) {
            if ($value === null) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        self::$originalEnv = [];
    }
}
