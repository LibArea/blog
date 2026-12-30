<?php

declare(strict_types=1);

/**
 * Песочница для интеграционных тестов админки.
 *
 * Копирует проект во временный каталог, ставит его на отдельную базу,
 * поднимает встроенный сервер PHP и даёт простой HTTP-клиент с cookie.
 * Рабочий .env и база разработчика не затрагиваются.
 */
final class TestApp
{
    private const RUN_TIMEOUT_SECONDS = 120;

    public string $dir;
    public string $db;
    public string $email;
    public string $password;
    public int $port = 0;

    /** Файл с логами встроенного сервера (чтобы буфер каналов не блокировал его). */
    public string $serverLog = '';

    /** @var resource|null */
    private $server = null;

    /** @var array<string, string> */
    private array $env;

    /** @var array<string, array{create:string, rows:list<array<string, mixed>>}>|null */
    private ?array $snapshot = null;

    /**
     * Шаблонная база после установки: один раз на процесс PHPUnit.
     *
     * @var array{db:string, env:string, lock:string}|null
     */
    private static ?array $template = null;

    private static bool $templateCleanupRegistered = false;

    /**
     * @param array<string, string> $env
     */
    private function __construct(string $dir, string $db, array $env)
    {
        $this->dir = $dir;
        $this->db = $db;
        $this->env = $env;
        $this->email = 'it-admin@example.com';
        $this->password = 'ItPass-2026-qa';
    }

    /**
     * Читает параметры тестовой базы только из TEST_DB_*.
     *
     * Рабочий .env не используется: без TEST_DB_HOST интеграционные тесты
     * пропускаются, чтобы случайно не подключиться к базе разработчика.
     *
     * @return array<string, string>
     */
    public static function databaseEnv(): array
    {
        return [
            'DB_HOST' => trim((string) (getenv('TEST_DB_HOST') ?: '')),
            'DB_PORT' => (string) (getenv('TEST_DB_PORT') ?: '3306'),
            'DB_USER' => getenv('TEST_DB_USER') !== false ? (string) getenv('TEST_DB_USER') : 'root',
            'DB_PASS' => getenv('TEST_DB_PASS') !== false ? (string) getenv('TEST_DB_PASS') : '',
        ];
    }

    /**
     * Проверка доступности сервера базы — для skip в окружениях без MySQL.
     *
     * @param array<string, string> $env
     */
    public static function databaseAvailable(array $env): bool
    {
        if (($env['DB_HOST'] ?? '') === '') {
            return false;
        }

        try {
            new PDO(
                'mysql:host=' . $env['DB_HOST'] . ';port=' . (int) $env['DB_PORT'],
                $env['DB_USER'],
                $env['DB_PASS'],
                [PDO::ATTR_TIMEOUT => 3]
            );

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Окружение дочерних процессов: параметры тестового стенда имеют приоритет
     * над унаследованным DB_* из окружения разработчика или CI.
     *
     * @return array<string, string>
     */
    private function processEnv(): array
    {
        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        $env['DB_HOST'] = (string) $this->env['DB_HOST'];
        $env['DB_PORT'] = (string) $this->env['DB_PORT'];
        $env['DB_USER'] = (string) $this->env['DB_USER'];
        $env['DB_PASS'] = (string) $this->env['DB_PASS'];
        $env['DB_NAME'] = $this->db;

        return $env;
    }

    public static function create(): self
    {
        $env = self::databaseEnv();
        $db = 'myblog_it_' . bin2hex(random_bytes(4));
        $dir = sys_get_temp_dir() . '/myblog-it-' . bin2hex(random_bytes(4));

        self::copyTree(dirname(__DIR__, 3), $dir);

        foreach (['', '/cache', '/logs', '/keys', '/backups'] as $sub) {
            @mkdir($dir . '/storage' . $sub, 0775, true);
        }
        file_put_contents($dir . '/storage/.htaccess', "Require all denied\n");

        $app = new self($dir, $db, $env);

        try {
            if (self::$template === null) {
                $app->install();
                self::captureTemplate($app);
            } else {
                $app->provisionFromTemplate();
            }
            $app->startServer();
        } catch (Throwable $e) {
            $app->stop();
            throw $e;
        }

        return $app;
    }

    public function pdo(): PDO
    {
        return $this->pdoFor($this->db);
    }

    private function pdoFor(string $database): PDO
    {
        return new PDO(
            'mysql:host=' . $this->env['DB_HOST'] . ';port=' . (int) $this->env['DB_PORT'] . ($database !== '' ? ';dbname=' . $database : '') . ';charset=utf8mb4',
            $this->env['DB_USER'],
            $this->env['DB_PASS'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            + \App\Services\Db\DbTimeZone::pdoOptions($this->timezone())
        );
    }

    /** Снимок установленной БД и её файлов для быстрого клонирования следующих стендов. */
    private static function captureTemplate(self $app): void
    {
        $templateDb = 'myblog_it_tpl_' . bin2hex(random_bytes(4));

        try {
            $app->copyDatabase($app->db, $templateDb);

            $env = file_get_contents($app->dir . '/.env');
            $lock = file_get_contents($app->dir . '/storage/installed.lock');
            if ($env === false || $lock === false) {
                throw new RuntimeException('Не найдены .env или storage/installed.lock после установки.');
            }
        } catch (Throwable $e) {
            try {
                $app->pdoFor('')->exec('DROP DATABASE IF EXISTS `' . $templateDb . '`');
            } catch (Throwable) {
                /* шаблон мог не создаться */
            }
            throw new RuntimeException('Не удалось подготовить шаблонную БД: ' . $e->getMessage(), 0, $e);
        }

        self::$template = ['db' => $templateDb, 'env' => $env, 'lock' => $lock];

        if (!self::$templateCleanupRegistered) {
            self::$templateCleanupRegistered = true;
            register_shutdown_function(static function (): void {
                self::dropTemplate();
            });
        }
    }

    /** Новый стенд получает копию шаблонной БД вместо повторного запуска миграций. */
    private function provisionFromTemplate(): void
    {
        if (self::$template === null) {
            throw new RuntimeException('Шаблонная БД не подготовлена.');
        }

        $this->copyDatabase(self::$template['db'], $this->db);

        $env = preg_replace(
            '/^DB_NAME=[^\r\n]*/m',
            'DB_NAME=' . $this->db,
            self::$template['env'],
            1,
            $count
        );
        if (!is_string($env) || $count !== 1) {
            throw new RuntimeException('В шаблонном .env не найдена строка DB_NAME.');
        }

        if (file_put_contents($this->dir . '/.env', $env) === false) {
            throw new RuntimeException('Не удалось записать .env стенда.');
        }

        $lockPath = $this->dir . '/storage/installed.lock';
        if (file_put_contents($lockPath, self::$template['lock']) === false) {
            throw new RuntimeException('Не удалось записать storage/installed.lock стенда.');
        }
        @chmod($lockPath, 0444);
    }

    /** Копирует схему и данные базы в новую базу на том же сервере MySQL. */
    private function copyDatabase(string $sourceDb, string $targetDb): void
    {
        $server = $this->pdoFor('');
        $server->exec('CREATE DATABASE `' . $targetDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo = $this->pdoFor($targetDb);
        $sourceEscaped = str_replace('`', '``', $sourceDb);

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        try {
            $tables = $pdo->query(
                "SHOW FULL TABLES FROM `{$sourceEscaped}` WHERE Table_type = 'BASE TABLE'"
            )->fetchAll(PDO::FETCH_COLUMN);

            foreach ($tables as $table) {
                $table = (string) $table;
                $escaped = str_replace('`', '``', $table);
                $create = $pdo->query(
                    "SHOW CREATE TABLE `{$sourceEscaped}`.`{$escaped}`"
                )->fetch(PDO::FETCH_NUM);

                if (!is_array($create) || !isset($create[1])) {
                    throw new RuntimeException('Не удалось получить структуру таблицы ' . $table . '.');
                }

                $pdo->exec((string) $create[1]);
                $fields = $pdo->query("SHOW COLUMNS FROM `{$sourceEscaped}`.`{$escaped}`")->fetchAll(PDO::FETCH_COLUMN);
                $columnSql = implode(',', array_map(
                    static fn (string $column): string => '`' . str_replace('`', '``', $column) . '`',
                    array_map('strval', $fields)
                ));
                $pdo->exec("INSERT INTO `{$escaped}` ({$columnSql}) SELECT {$columnSql} FROM `{$sourceEscaped}`.`{$escaped}`");
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private static function dropTemplate(): void
    {
        $template = self::$template;
        self::$template = null;

        if ($template === null) {
            return;
        }

        try {
            $env = self::databaseEnv();
            $pdo = new PDO(
                'mysql:host=' . $env['DB_HOST'] . ';port=' . (int) $env['DB_PORT'] . ';charset=utf8mb4',
                $env['DB_USER'],
                $env['DB_PASS'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $pdo->exec('DROP DATABASE IF EXISTS `' . $template['db'] . '`');
        } catch (Throwable) {
            /* при завершении процесса ошибка очистки не должна ронять прогон */
        }
    }

    /** Часовой пояс приложения песочницы. */
    public function timezone(): string
    {
        return $this->env['APP_TIMEZONE'] ?? \App\Services\Db\DbTimeZone::DEFAULT_TIMEZONE;
    }

    public function url(string $path = '/'): string
    {
        return 'http://127.0.0.1:' . $this->port . $path;
    }

    public function client(): TestClient
    {
        return new TestClient($this);
    }

    /**
     * Вернуть стенд к исходному состоянию после установки:
     * БД восстанавливается из снимка, временные файлы очищаются.
     *
     * Первый вызов только снимает снимок — до первого теста база ещё чистая.
     */
    public function reset(): void
    {
        if ($this->snapshot === null) {
            $this->snapshot = $this->captureDatabase();
        } else {
            $this->restoreDatabase($this->snapshot);
        }

        $this->cleanMutableFiles();
    }

    /** @return array<string, array{create:string, rows:list<array<string, mixed>>}> */
    private function captureDatabase(): array
    {
        $pdo = $this->pdo();
        $tables = [];
        $names = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);

        foreach ($names as $name) {
            $escaped = str_replace('`', '``', (string) $name);
            $create = (string) $pdo->query('SHOW CREATE TABLE `' . $escaped . '`')->fetch(PDO::FETCH_NUM)[1];
            $fields = $pdo->query('SHOW COLUMNS FROM `' . $escaped . '`')->fetchAll(PDO::FETCH_COLUMN);
            $columnSql = implode(',', array_map(
                static fn (string $column): string => '`' . str_replace('`', '``', $column) . '`',
                array_map('strval', $fields)
            ));
            $rows = $pdo->query('SELECT ' . $columnSql . ' FROM `' . $escaped . '`')->fetchAll(PDO::FETCH_ASSOC);
            $tables[(string) $name] = ['create' => $create, 'rows' => $rows];
        }

        return $tables;
    }

    /** @param array<string, array{create:string, rows:list<array<string, mixed>>}> $snapshot */
    private function restoreDatabase(array $snapshot): void
    {
        $pdo = $this->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        // Схему не пересоздаём: DDL в MySQL медленный, поэтому чистим данные
        // и вставляем исходные строки в одной транзакции.
        $current = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($current as $name) {
            $name = (string) $name;
            if (!isset($snapshot[$name])) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $name) . '`');
            }
        }

        $pdo->beginTransaction();

        try {
            foreach ($snapshot as $name => $table) {
                $escaped = str_replace('`', '``', (string) $name);
                $pdo->exec('DELETE FROM `' . $escaped . '`');

                if ($table['rows'] === []) {
                    continue;
                }

                $columns = array_keys($table['rows'][0]);
                $columnSql = '`' . implode('`,`', array_map(static fn (string $c): string => str_replace('`', '``', $c), $columns)) . '`';
                $values = [];

                foreach ($table['rows'] as $row) {
                    $parts = [];
                    foreach ($columns as $column) {
                        $value = $row[$column] ?? null;
                        $parts[] = $value === null ? 'NULL' : $pdo->quote((string) $value);
                    }
                    $values[] = '(' . implode(',', $parts) . ')';
                }

                foreach (array_chunk($values, 100) as $chunk) {
                    $pdo->exec('INSERT INTO `' . $escaped . '` (' . $columnSql . ') VALUES ' . implode(',', $chunk));
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function cleanMutableFiles(): void
    {
        foreach ([
            '/storage/cache',
            '/storage/backups',
            '/storage/backup',
            '/storage/tmp',
            '/storage/exports',
        ] as $dir) {
            self::clearDirectory($this->dir . $dir);
        }

        self::clearDirectory($this->dir . '/storage/logs', ['php-server.log']);
        self::clearDirectory($this->dir . '/public/uploads', ['.gitkeep']);

        if (is_dir($this->dir . '/blank')) {
            self::removeTree($this->dir . '/blank');
        }
        if (is_file($this->dir . '/probe.json')) {
            @unlink($this->dir . '/probe.json');
        }
    }

    /** @param list<string> $keep */
    private static function clearDirectory(string $dir, array $keep = []): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $keep, true)) {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
    }

    public function stop(): void
    {
        if (is_resource($this->server)) {
            @proc_terminate($this->server);
            @proc_close($this->server);
            $this->server = null;
        }

        try {
            $this->pdo()->exec('DROP DATABASE IF EXISTS `' . $this->db . '`');
        } catch (Throwable) {
            /* база могла не создаться */
        }

        self::removeTree($this->dir);
    }

    private function install(): void
    {
        $command = [
            PHP_BINARY,
            'bin/install.php',
            '--host=' . $this->env['DB_HOST'],
            '--port=' . (int) $this->env['DB_PORT'],
            '--name=' . $this->db,
            '--user=' . $this->env['DB_USER'],
            '--pass=' . $this->env['DB_PASS'],
            '--email=' . $this->email,
            '--username=itadmin',
            '--password=' . $this->password,
            '--site-name=Integration test',
            '--site-description=Integration test',
        ];

        $output = $this->run($command);

        if (!is_file($this->dir . '/storage/installed.lock')) {
            throw new RuntimeException("Установка не завершилась:\n" . $output);
        }
    }

    private function startServer(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $port = random_int(8200, 8899);

            // stdout/stderr пишем в файлы, а не в каналы: буфер канала (~4 КБ)
            // заполняется логами запросов и блокирует однопоточный php -S
            // (следующие запросы уходят в HTTP 0). Файл не растёт, канал не забивается.
            $this->serverLog = $this->dir . '/storage/logs/php-server.log';
            $descriptors = [
                1 => ['file', $this->serverLog, 'a'],
                2 => ['file', $this->serverLog, 'a'],
            ];
            $process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', 'public', 'public/index.php'],
                $descriptors,
                $pipes,
                $this->dir,
                $this->processEnv()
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

        throw new RuntimeException('Не удалось запустить встроенный сервер PHP.');
    }

    /**
     * @param array<int, string> $command
     * @param int|null $timeoutSeconds null — RUN_TIMEOUT_SECONDS; параметр нужен для юнит-тестов таймаута.
     */
    private function run(array $command, ?int $timeoutSeconds = null): string
    {
        $configuredTimeout = (int) (getenv('TEST_APP_RUN_TIMEOUT') ?: 0);
        $timeoutSeconds ??= $configuredTimeout > 0 ? $configuredTimeout : self::RUN_TIMEOUT_SECONDS;

        // Вывод пишем в файлы, а не в каналы: переполненный буфер канала
        // блокирует дочерний процесс и приводит к ложному таймауту.
        $token = bin2hex(random_bytes(4));
        $stdoutLog = $this->dir . '/.testapp-out-' . $token . '.log';
        $stderrLog = $this->dir . '/.testapp-err-' . $token . '.log';
        $descriptors = [1 => ['file', $stdoutLog, 'w'], 2 => ['file', $stderrLog, 'w']];
        $process = proc_open($command, $descriptors, $pipes, $this->dir, $this->processEnv());

        if (!is_resource($process)) {
            @unlink($stdoutLog);
            @unlink($stderrLog);
            throw new RuntimeException('Не удалось запустить процесс установки.');
        }

        $deadline = microtime(true) + $timeoutSeconds;
        $timedOut = true;

        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $timedOut = false;
                break;
            }

            usleep(50000);
        }

        if ($timedOut) {
            @proc_terminate($process);
            usleep(200000);
            $status = proc_get_status($process);
            if ($status['running']) {
                @proc_terminate($process, 9);
                usleep(100000);
            }
        }

        proc_close($process);
        $output = (string) @file_get_contents($stdoutLog) . (string) @file_get_contents($stderrLog);
        @unlink($stdoutLog);
        @unlink($stderrLog);

        if ($timedOut) {
            throw new RuntimeException(
                sprintf('Процесс установки не завершился за %d с и был остановлен.', $timeoutSeconds)
                . ($output !== '' ? "\n" . $output : '')
            );
        }

        return $output;
    }

    private static function copyTree(string $from, string $to): void
    {
        $skip = ['.git', '.github', '.osp', 'dist', 'tests', 'storage', '.phpunit.cache', '.idea', '.vscode'];
        $skipFiles = ['.env', 'phpunit.xml', 'phpstan.neon', 'phpstan-baseline.neon', 'composer.phar'];

        @mkdir($to, 0775, true);

        // На Windows копирование тысяч файлов силами PHP заметно медленнее
        // robocopy; если утилита доступна, используем её.
        if (DIRECTORY_SEPARATOR === '\\' && function_exists('proc_open')) {
            $process = @proc_open(
                ['robocopy', $from, $to, '/E', '/MT:16', '/NFL', '/NDL', '/NJH', '/NJS', '/NP',
                    '/XD', ...$skip, '/XF', ...$skipFiles],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $from
            );
            if (is_resource($process)) {
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $code = proc_close($process);
                if ($code >= 0 && $code < 8) {
                    return;
                }
            }
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($items as $item) {
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($from) + 1));
            $first = explode('/', $relative)[0];

            if (in_array($first, $skip, true) || in_array($relative, $skipFiles, true)) {
                continue;
            }

            $target = $to . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

            if ($item->isDir()) {
                @mkdir($target, 0775, true);
                continue;
            }

            @mkdir(dirname($target), 0775, true);
            copy($item->getPathname(), $target);
        }
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($path);
    }
}
