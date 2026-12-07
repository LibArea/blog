<?php

declare(strict_types=1);

require_once __DIR__ . '/../Bootstrap/Env.php';

/**
 * Установщик блога: требования, подключение к БД, миграции, администратор, настройки.
 *
 * Класс намеренно не зависит от фреймворка (кроме автозагрузки зависимостей),
 * чтобы работать до настройки приложения. Миграции выполняются внутри PHP
 * через API Phinx — без exec() и консоли: на обычном хостинге это часто запрещено.
 */
final class Installer
{
    public const MIN_PHP = '8.2.0';

    private string $root;

    /** @var array<string,string> */
    private array $db = [];

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? dirname(__DIR__, 2);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function lockPath(): string
    {
        return $this->root . '/storage/installed.lock';
    }

    public function isInstalled(): bool
    {
        return is_file($this->lockPath());
    }

    public function lock(string $siteName = ''): void
    {
        $dir = dirname($this->lockPath());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        file_put_contents($this->lockPath(), json_encode([
            'installed_at' => date('c'),
            'site' => $siteName,
            'php' => PHP_VERSION,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    /**
     * Проверка окружения.
     *
     * @return list<array{label:string,ok:bool,hint:string}>
     */
    public function requirements(): array
    {
        $checks = [];

        $checks[] = [
            'label' => 'PHP ' . self::MIN_PHP . '+',
            'ok' => version_compare(PHP_VERSION, self::MIN_PHP, '>='),
            'hint' => 'сейчас ' . PHP_VERSION,
        ];

        foreach (['pdo_mysql', 'mbstring', 'gd', 'fileinfo', 'json', 'session', 'exif'] as $ext) {
            $checks[] = [
                'label' => 'Расширение ' . $ext,
                'ok' => extension_loaded($ext),
                'hint' => extension_loaded($ext) ? 'подключено' : 'не найдено в php.ini',
            ];
        }

        $envPath = $this->root . '/.env';
        $envWritable = is_file($envPath) ? is_writable($envPath) : is_writable($this->root);
        $checks[] = [
            'label' => 'Запись в .env',
            'ok' => $envWritable,
            'hint' => $envWritable ? 'доступно' : 'нужны права на запись в корень проекта',
        ];

        foreach (['config', 'storage', 'public/uploads'] as $dir) {
            $path = $this->root . '/' . $dir;
            $ok = is_dir($path) && is_writable($path);
            $checks[] = [
                'label' => 'Запись в ' . $dir . '/',
                'ok' => $ok,
                'hint' => $ok ? 'доступно' : 'нужны права на запись',
            ];
        }

        $checks[] = [
            'label' => 'Зависимости установлены',
            'ok' => is_file($this->root . '/vendor/autoload.php'),
            'hint' => 'нет vendor/ — возьмите релизный архив или выполните composer install',
        ];

        $checks[] = [
            'label' => 'Установка ещё не выполнена',
            'ok' => !$this->isInstalled(),
            'hint' => $this->isInstalled() ? 'найден storage/installed.lock' : 'чисто',
        ];

        return $checks;
    }

    public function requirementsPassed(): bool
    {
        foreach ($this->requirements() as $check) {
            if (!$check['ok']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Проверить подключение (при необходимости создать базу).
     *
     * @return array{ok:bool,error?:string}
     */
    public function testDatabase(string $host, int $port, string $name, string $user, string $pass, bool $create = true): array
    {
        if ($name === '' || !preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            return ['ok' => false, 'error' => 'Имя базы: только латиница, цифры и подчёркивание.'];
        }

        try {
            $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port);
            $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            $exists = (bool) $pdo->query('SHOW DATABASES LIKE ' . $pdo->quote($name))->fetchColumn();
            if (!$exists) {
                if (!$create) {
                    return ['ok' => false, 'error' => 'База данных не найдена.'];
                }
                $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            }

            $pdo->exec('USE `' . $name . '`');

            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Подключение не удалось: ' . $e->getMessage()];
        }
    }

    /**
     * Записать доступы к БД в .env и добавить недостающие служебные параметры.
     */
    public function writeConfig(string $host, int $port, string $name, string $user, string $pass): void
    {
        $values = [
            'DB_HOST' => $host,
            'DB_PORT' => (string) $port,
            'DB_NAME' => $name,
            'DB_USER' => $user,
            'DB_PASS' => $pass,
        ];

        $path = $this->root . '/.env';
        $existing = [];
        $lines = [];

        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $trimmed = trim($line);
                if ($trimmed !== '' && $trimmed[0] !== '#' && str_contains($trimmed, '=')) {
                    $key = trim(explode('=', $trimmed, 2)[0]);
                    $existing[$key] = trim((string) substr($trimmed, strlen($key) + 1));
                    if (array_key_exists($key, $values)) {
                        continue;
                    }
                }
                $lines[] = $line;
            }
        }

        // Ключ подписи: без него токены и ссылки превью не переживут перенос сайта.
        if (($existing['APP_KEY'] ?? '') === '' || strlen((string) $existing['APP_KEY']) < 32) {
            $values['APP_KEY'] = bin2hex(random_bytes(32));
        }

        // Адрес сайта: нужен для sitemap, RSS и OpenGraph вне HTTP-запроса.
        $currentUrl = $existing['APP_URL'] ?? '';
        if ($currentUrl === '' || $currentUrl === 'https://example.com') {
            $url = $this->detectUrl();
            if ($url !== '') {
                $values['APP_URL'] = $url;
            }
        }

        while ($lines !== [] && trim((string) end($lines)) === '') {
            array_pop($lines);
        }
        if ($lines !== []) {
            $lines[] = '';
        }

        foreach ($values as $key => $value) {
            $lines[] = $key . '=' . $this->envValue($value);
        }

        if (file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL) === false) {
            throw new RuntimeException('Не удалось записать .env');
        }

        $this->db = [
            'DB_HOST' => $host,
            'DB_PORT' => (string) $port,
            'DB_NAME' => $name,
            'DB_USER' => $user,
            'DB_PASS' => $pass,
        ];

        foreach ($values as $key => $value) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    /** Значение для .env: в кавычках, если есть пробелы, решётки или кавычки. */
    private function envValue(string $value): string
    {
        if ($value !== '' && strpbrk($value, " \t\r\n#\"'\\") !== false) {
            return '"' . addcslashes($value, "\\\"\n\r") . '"';
        }

        return $value;
    }

    /** Адрес сайта по текущему запросу (в CLI — из APP_URL, если уже задан). */
    private function detectUrl(): string
    {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));

        if ($host === '') {
            return '';
        }

        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

        return ($https ? 'https' : 'http') . '://' . $host;
    }

    /**
     * Выполнить миграции Phinx внутри PHP — без exec() и консоли.
     *
     * @return array{ok:bool,output:string}
     */
    public function migrate(): array
    {
        return $this->migrateWith($this->db !== [] ? $this->db : $this->envDatabase());
    }

    /**
     * @param array<string,string> $db
     * @return array{ok:bool,output:string}
     */
    public function migrateWith(array $db): array
    {
        $autoload = $this->root . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            return ['ok' => false, 'output' => 'Не найден vendor/autoload.php — возьмите релизный архив или выполните composer install.'];
        }

        require_once $autoload;

        if (!is_dir($this->root . '/db/migrations')) {
            return ['ok' => false, 'output' => 'Не найден каталог db/migrations.'];
        }

        try {
            $config = new \Phinx\Config\Config([
                'paths' => [
                    'migrations' => $this->root . '/db/migrations',
                    'seeds' => $this->root . '/db/seeds',
                ],
                'environments' => [
                    'default_migration_table' => 'phinxlog',
                    'default_environment' => 'install',
                    'install' => [
                        'adapter' => 'mysql',
                        'host' => $db['DB_HOST'] ?? 'localhost',
                        'port' => (int) ($db['DB_PORT'] ?? 3306),
                        'name' => $db['DB_NAME'] ?? '',
                        'user' => $db['DB_USER'] ?? '',
                        'pass' => $db['DB_PASS'] ?? '',
                        'charset' => 'utf8mb4',
                        'collation' => 'utf8mb4_unicode_ci',
                    ],
                ],
            ]);

            $output = new \Symfony\Component\Console\Output\BufferedOutput();
            $manager = new \Phinx\Migration\Manager(
                $config,
                new \Symfony\Component\Console\Input\StringInput(''),
                $output
            );

            $manager->migrate('install');

            return ['ok' => true, 'output' => trim($output->fetch())];
        } catch (Throwable $e) {
            return ['ok' => false, 'output' => $e->getMessage()];
        }
    }

    /**
     * @return array<string,string>
     */
    private function envDatabase(): array
    {
        \App\Bootstrap\Env::load($this->root . '/.env');

        return [
            'DB_HOST' => (string) (getenv('DB_HOST') ?: 'localhost'),
            'DB_PORT' => (string) (getenv('DB_PORT') ?: '3306'),
            'DB_NAME' => (string) (getenv('DB_NAME') ?: 'myblog'),
            'DB_USER' => (string) (getenv('DB_USER') ?: 'root'),
            'DB_PASS' => (string) (getenv('DB_PASS') === false ? '' : getenv('DB_PASS')),
        ];
    }

    /** Подключение к уже настроенной базе (по значениям из .env). */
    public function pdo(): PDO
    {
        if ($this->db === []) {
            $this->db = $this->envDatabase();
        }

        $dsn = 'mysql:host=' . $this->db['DB_HOST']
            . ';port=' . $this->db['DB_PORT']
            . ';dbname=' . $this->db['DB_NAME']
            . ';charset=utf8mb4';

        return new PDO($dsn, $this->db['DB_USER'], $this->db['DB_PASS'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    /** Есть ли уже таблица users (признак применённых миграций). */
    public function hasSchema(): bool
    {
        try {
            $this->pdo()->query('SELECT 1 FROM `users` LIMIT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Создать администратора и заполнить настройки сайта.
     *
     * @return array{ok:bool,error?:string}
     */
    public function createAdmin(string $email, string $username, string $password, string $siteName, string $siteDescription = ''): array
    {
        $email = trim($email);
        $username = trim($username);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Некорректный email.'];
        }
        if (mb_strlen($username) < 3 || mb_strlen($username) > 50) {
            return ['ok' => false, 'error' => 'Имя пользователя: от 3 до 50 символов.'];
        }
        if ($siteName === '' || mb_strlen($siteName) > 150) {
            return ['ok' => false, 'error' => 'Название сайта: от 1 до 150 символов.'];
        }

        $policy = 'App\\Services\\Security\\PasswordPolicy';
        if (is_file($this->root . '/vendor/autoload.php')) {
            require_once $this->root . '/vendor/autoload.php';
        }
        if (class_exists($policy)) {
            $problem = $policy::check($password, $email, $username);
            if ($problem !== null) {
                return ['ok' => false, 'error' => $problem];
            }
        } elseif (mb_strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Пароль должен быть не короче 8 символов.'];
        }

        try {
            $pdo = $this->pdo();

            $stmt = $pdo->prepare('SELECT `id` FROM `users` WHERE `email` = ? LIMIT 1');
            $stmt->execute([$email]);
            if ($stmt->fetchColumn()) {
                return ['ok' => false, 'error' => 'Пользователь с таким email уже существует.'];
            }

            $pdo->prepare(
                'INSERT INTO `users` (`username`, `email`, `password`, `role`, `is_active`, `created_at`, `updated_at`)
                 VALUES (?, ?, ?, "admin", 1, NOW(), NOW())'
            )->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT)]);

            $this->seedSettings($pdo, $siteName, $siteDescription);

            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Не удалось создать администратора: ' . $e->getMessage()];
        }
    }

    private function seedSettings(PDO $pdo, string $siteName, string $siteDescription): void
    {
        $rows = [
            'site.name' => $siteName,
            'site.description' => $siteDescription,
            'site.posts_per_page' => '10',
            'site.registration_enabled' => '1',
            // Секретная ссылка обслуживания: /cron/{token}. Видна в админке.
            'service.cron_token' => bin2hex(random_bytes(16)),
        ];

        $stmt = $pdo->prepare(
            'INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`)
             VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `updated_at` = NOW()'
        );

        foreach ($rows as $key => $value) {
            $stmt->execute([$key, $value]);
        }
    }
}
