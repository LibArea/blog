<?php

declare(strict_types=1);

use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/TestApp.php';

/**
 * Секреты не должны попадать в архив бэкапа: .env и installed.lock
 * намеренно исключены из BackupService::create() по умолчанию, но включаются
 * явной опцией $includeEnv. Тесты пропускаются, если MySQL недоступен.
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

    public function testBackupExcludesEnvAndInstalledLockByDefault(): void
    {
        $root = $this->prepareRoot();

        $result = (new BackupService($root))->create(keep: 7);
        $this->assertTrue($result['ok'], $result['error'] ?? '');

        $names = self::archiveNames($result['path']);
        $this->assertContains('db.sql', $names, 'В архиве должен быть дамп базы.');
        $this->assertNotContains('.env', $names, 'Файл .env не должен попадать в бэкап.');
        $this->assertNotContains('installed.lock', $names, 'installed.lock не должен попадать в бэкап.');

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
            $create = $pdo->query('SHOW CREATE TABLE posts')->fetch(PDO::FETCH_NUM);
            $this->assertStringContainsString('WITH PARSER `ngram`', (string) $create[1]);
        }

        self::cleanup($root, $result['path']);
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
