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
     * Читает параметры базы из .env проекта, чтобы не дублировать настройки.
     *
     * @return array<string, string>
     */
    public static function databaseEnv(): array
    {
        $env = [];
        $path = dirname(__DIR__, 3) . '/.env';
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $env[trim($key)] = trim($value, " \t\"'");
            }
        }

        $env['DB_HOST'] = getenv('TEST_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1');
        $env['DB_PORT'] = getenv('TEST_DB_PORT') ?: ($env['DB_PORT'] ?? '3306');
        $env['DB_USER'] = getenv('TEST_DB_USER') ?: ($env['DB_USER'] ?? 'root');
        $env['DB_PASS'] = getenv('TEST_DB_PASS') !== false ? (string) getenv('TEST_DB_PASS') : ($env['DB_PASS'] ?? '');

        return $env;
    }

    /**
     * Проверка доступности сервера базы — для skip в окружениях без MySQL.
     *
     * @param array<string, string> $env
     */
    public static function databaseAvailable(array $env): bool
    {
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
        $app->install();
        $app->startServer();

        return $app;
    }

    public function pdo(): PDO
    {
        return new PDO(
            'mysql:host=' . $this->env['DB_HOST'] . ';port=' . (int) $this->env['DB_PORT'] . ';dbname=' . $this->db . ';charset=utf8mb4',
            $this->env['DB_USER'],
            $this->env['DB_PASS'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            + \App\Services\Db\DbTimeZone::pdoOptions($this->timezone())
        );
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

        throw new RuntimeException('Не удалось запустить встроенный сервер PHP.');
    }

    /**
     * @param array<int, string> $command
     */
    private function run(array $command): string
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, $this->dir);

        if (!is_resource($process)) {
            throw new RuntimeException('Не удалось запустить процесс установки.');
        }

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return (string) $output;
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
