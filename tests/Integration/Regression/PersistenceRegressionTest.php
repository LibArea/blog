<?php

declare(strict_types=1);

require_once __DIR__ . '/ReviewTestCase.php';

/**
 * Регрессионные проверки персистентности (бэкап/восстановление/импорт).
 */
#[\PHPUnit\Framework\Attributes\Group('integration')]
final class PersistenceRegressionTest extends ReviewTestCase
{
    public function testKarmaFeedWorksAfterFreshInstall(): void
    {
        $db = $this->app->pdo();
        $enabled = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'plugins.enabled'")->fetchColumn();
        self::assertContains('karma', json_decode($enabled, true, 512, JSON_THROW_ON_ERROR));
        $response = $this->app->client()->request('/?sort=karma', null, false);
        self::assertSame(200, $response['status'], 'Лента должна работать без переактивации плагина.');
        foreach (['user_karma', 'karma_log'] as $table) {
            self::assertSame($table, $db->query("SHOW TABLES LIKE '$table'")->fetchColumn());
        }
    }

    public function testGeneratedConfigOverridesExampleInFreshProcess(): void
    {
        $blank = $this->app->dir . '/blank';
        self::assertTrue(mkdir($blank));
        self::assertTrue(copy($this->app->dir . '/.env.example', $blank . '/.env'));
        $this->php('-r', <<<'PHP'
            require 'vendor/autoload.php';
            $_SERVER['HTTP_HOST'] = 'blog.localhost';
            (new App\Services\Installer(getcwd() . '/blank'))->writeConfig('127.0.0.1', 3306, $argv[1], 'test', '');
            PHP, '--', $this->app->db);

        $loaded = $this->php('-r', <<<'PHP'
            require 'vendor/autoload.php';
            App\Bootstrap\Env::load('blank/.env');
            echo json_encode([getenv('APP_URL'), strlen((string) getenv('APP_KEY')) >= 32]);
            PHP);
        self::assertSame(['http://blog.localhost', true], json_decode($loaded, true, 512, JSON_THROW_ON_ERROR));
    }

    public function testRestoreWithConfigReplacesReadOnlyLock(): void
    {
        $lock = $this->app->dir . '/storage/installed.lock';
        self::assertTrue(chmod($lock, 0444));
        clearstatcache(true, $lock);
        if (is_writable($lock)) {
            self::markTestSkipped('Нужен непривилегированный пользователь, которому недоступна запись в файл 0444.');
        }

        // Загрузить классы только из песочницы, чтобы CacheCleaner работал в ней.
        $result = $this->php('-r', <<<'PHP'
            require 'vendor/autoload.php';
            App\Bootstrap\Env::load('.env');
            if (getenv('DB_NAME') !== $argv[1] || !preg_match('/^myblog_it_[a-f0-9]{8}$/D', $argv[1])) {
                throw new RuntimeException('Ожидалась отдельная база TestApp.');
            }
            $db = App\Services\Backup\BackupService::connection();
            if ($db->query('SELECT DATABASE()')->fetchColumn() !== $argv[1]) {
                throw new RuntimeException('Подключение не к базе TestApp.');
            }
            $backup = (new App\Services\Backup\BackupService(getcwd()))->create(7, true);
            if (!$backup['ok']) {
                throw new RuntimeException($backup['error']);
            }
            $initial = file_get_contents('.env');
            file_put_contents('.env', "\n# changed\n", FILE_APPEND);
            $db->exec("UPDATE settings SET setting_value = 'Changed' WHERE setting_key = 'site.name'");
            $restore = (new App\Services\Backup\RestoreService(getcwd()))->restore($backup['path'], true);
            echo json_encode([$restore['ok'], $restore['error'] ?? '', file_get_contents('.env') === $initial]);
            PHP, '--', $this->app->db);
        [$ok, $error, $configRestored] = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($ok, $error);
        self::assertTrue($configRestored);
        self::assertSame('Integration test', $this->app->pdo()->query(
            "SELECT setting_value FROM settings WHERE setting_key = 'site.name'"
        )->fetchColumn());
        clearstatcache(true, $lock);
        self::assertSame(0444, fileperms($lock) & 0777);
    }

    public function testRestoreWithConfigRollsBackWithoutLocalLock(): void
    {
        $pdo = $this->app->pdo();
        $originalName = (string) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'site.name'")->fetchColumn();
        $envPath = $this->app->dir . '/.env';
        $envBefore = (string) file_get_contents($envPath);
        $uploads = $this->app->dir . '/public/uploads';
        if (!is_dir($uploads)) {
            mkdir($uploads, 0775, true);
        }
        $sample = $uploads . '/restore-rollback-sample.txt';
        file_put_contents($sample, 'sample');

        try {
            $result = $this->php('-r', <<<'PHP'
                require 'vendor/autoload.php';
                App\Bootstrap\Env::load('.env');
                if (getenv('DB_NAME') !== $argv[1] || !preg_match('/^myblog_it_[a-f0-9]{8}$/D', $argv[1])) {
                    throw new RuntimeException('Ожидалась отдельная база TestApp.');
                }
                $db = App\Services\Backup\BackupService::connection();
                if ($db->query('SELECT DATABASE()')->fetchColumn() !== $argv[1]) {
                    throw new RuntimeException('Подключение не к базе TestApp.');
                }
                $backup = (new App\Services\Backup\BackupService(getcwd()))->create(7, true);
                if (!$backup['ok']) {
                    throw new RuntimeException($backup['error']);
                }
                $db->exec("UPDATE settings SET setting_value = 'Before restore' WHERE setting_key = 'site.name'");
                file_put_contents('.env', "\n# before-restore\n", FILE_APPEND);
                $lock = getcwd() . '/storage/installed.lock';
                $lockContent = is_file($lock) ? file_get_contents($lock) : null;
                if (is_file($lock)) {
                    @chmod($lock, 0666);
                    if (!unlink($lock)) {
                        throw new RuntimeException('Не удалось убрать installed.lock.');
                    }
                }
                if (!mkdir($lock)) {
                    throw new RuntimeException('Не удалось создать каталог вместо installed.lock.');
                }
                try {
                    $restore = (new App\Services\Backup\RestoreService(getcwd()))->restore($backup['path'], true);
                    $after = (string) $db->query("SELECT setting_value FROM settings WHERE setting_key = 'site.name'")->fetchColumn();
                    echo json_encode([
                        'ok' => $restore['ok'],
                        'error' => $restore['error'] ?? '',
                        'after' => $after,
                        'env_kept' => str_contains((string) file_get_contents('.env'), 'before-restore'),
                    ]);
                } finally {
                    @rmdir($lock);
                    if ($lockContent !== null) {
                        file_put_contents($lock, $lockContent);
                        @chmod($lock, 0444);
                    }
                }
                PHP, '--', $this->app->db);
            $decoded = json_decode($result, true);
            self::assertIsArray($decoded, 'Ответ скрипта: ' . $result);

            self::assertFalse($decoded['ok']);
            self::assertSame('Before restore', $decoded['after'], (string) $decoded['error']);
            self::assertStringContainsString('Состояние возвращено из страховочной копии', (string) $decoded['error']);
            self::assertTrue($decoded['env_kept']);
        } finally {
            file_put_contents($envPath, $envBefore);
            @unlink($sample);
            $stmt = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'site.name'");
            $stmt->execute([$originalName]);
        }
    }

    public function testRepeatedImportReusesCover(): void
    {
        $media = ['id' => 1, 'path' => 'uploads/probe.webp', 'mime' => 'image/webp', 'purpose' => 'post'];
        $post = ['id' => 1, 'title' => 'Probe', 'slug' => 'probe', 'type' => 'post', 'status' => 'draft', 'cover_id' => 1];
        self::assertTrue(imagewebp(imagecreatetruecolor(10, 10), $this->app->dir . '/public/' . $media['path']));
        file_put_contents($this->app->dir . '/probe.json', json_encode([
            'meta' => ['format' => 'libarea-blog-export', 'format_version' => 2],
            'media' => [$media],
            'posts' => [$post],
        ], JSON_THROW_ON_ERROR));

        $this->php('console', 'import', 'probe.json');
        $this->php('console', 'import', 'probe.json');
        $db = $this->app->pdo();
        $ids = $db->query("SELECT id FROM media WHERE path = 'uploads/probe.webp'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(1, $ids);
        $covers = $db->query("SELECT slug, cover_id FROM posts WHERE slug LIKE 'probe%' ORDER BY slug")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame(['probe' => $ids[0], 'probe-2' => $ids[0]], $covers);
    }

    private function php(string ...$arguments): string
    {
        $env = ['PATH' => '/usr/local/bin:/usr/bin:/bin'];
        // На Windows без SystemRoot ломается резолвинг имени хоста БД.
        $systemRoot = getenv('SystemRoot');
        if (is_string($systemRoot) && $systemRoot !== '') {
            $env['SystemRoot'] = $systemRoot;
            $env['SYSTEMROOT'] = $systemRoot;
            $env['TEMP'] = (string) getenv('TEMP');
            $env['TMP'] = (string) getenv('TMP');
        }

        $process = proc_open(
            [PHP_BINARY, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->app->dir,
            $env
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), trim($output));

        return trim($output);
    }
}
