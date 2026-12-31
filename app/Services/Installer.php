<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../Bootstrap/Env.php';
require_once __DIR__ . '/Security/SessionPolicy.php';

/**
 * Установщик блога: требования, подключение к БД, миграции, администратор, настройки.
 *
 * Класс намеренно не зависит от фреймворка (кроме автозагрузки зависимостей),
 * чтобы работать до настройки приложения. Миграции выполняются внутри PHP
 * через phphleb/migration (за контрактом App\Contracts\MigrationRunner) — без
 * exec() и консоли: на обычном хостинге это часто запрещено.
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

    /** Записать отметку об установке. false — файл не создан, мастер не завершён. */
    public function lock(string $siteName = ''): bool
    {
        $dir = dirname($this->lockPath());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $path = $this->lockPath();

        // Повторный запуск мастера не перезаписывает отметку об установке.
        if (is_file($path)) {
            @chmod($path, 0444);
            $this->clearInstallToken();

            return true;
        }

        $written = @file_put_contents($path, json_encode([
            'installed_at' => date('c'),
            'site' => $siteName,
            'php' => PHP_VERSION,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        // Только чтение: случайная перезапись через веб-процесс не пройдёт.
        @chmod($path, 0444);

        if ($written === false || !is_file($path)) {
            return false;
        }

        $this->clearInstallToken();

        return true;
    }

    /**
     * Одноразовый секрет веб-мастера: создаётся при первом открытии формы
     * и удаляется после успешной установки. Прямой POST без формы отклоняется.
     */
    public function installToken(): string
    {
        $path = $this->installTokenPath();
        if (is_file($path)) {
            $current = trim((string) @file_get_contents($path));
            if ($current !== '') {
                return $current;
            }
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $token = bin2hex(random_bytes(24));
        @file_put_contents($path, $token);
        @chmod($path, 0600);

        return $token;
    }

    public function verifyInstallToken(string $token): bool
    {
        $expected = trim((string) @file_get_contents($this->installTokenPath()));

        return $expected !== '' && hash_equals($expected, trim($token));
    }

    public function installTokenPath(): string
    {
        return $this->root . '/storage/install.token';
    }

    private function clearInstallToken(): void
    {
        $path = $this->installTokenPath();
        if (is_file($path)) {
            @unlink($path);
        }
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
        if ($name === '' || strlen($name) > 64 || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]*$/', $name)) {
            return ['ok' => false, 'error' => 'Имя базы: латиница, цифры, подчёркивание и дефис; до 64 символов.'];
        }

        try {
            $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port);
            $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            $existsStatement = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?'
            );
            $existsStatement->execute([$name]);
            $exists = (int) $existsStatement->fetchColumn() > 0;
            if (!$exists) {
                if (!$create) {
                    return ['ok' => false, 'error' => 'База данных не найдена.'];
                }
                $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            }

            $pdo->exec('USE `' . $name . '`');

            return ['ok' => true];
        } catch (Throwable $e) {
            $this->logFailure('db.connect', $e);

            return ['ok' => false, 'error' => 'Не удалось подключиться к базе данных. Проверьте сервер, имя базы и доступы.'];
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
        $rawLines = is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [];

        foreach ($rawLines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && $trimmed[0] !== '#' && str_contains($trimmed, '=')) {
                $key = trim(explode('=', $trimmed, 2)[0]);
                if (!array_key_exists($key, $existing)) {
                    $existing[$key] = trim((string) substr($trimmed, strlen($key) + 1));
                }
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

        // Все заменяемые ключи вычислены заранее: старые строки (в том числе
        // шаблонные из .env.example) убираем, чтобы ключ встречался один раз.
        $lines = [];
        foreach ($rawLines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && $trimmed[0] !== '#' && str_contains($trimmed, '=')) {
                $key = trim(explode('=', $trimmed, 2)[0]);
                if (array_key_exists($key, $values)) {
                    continue;
                }
            }
            $lines[] = $line;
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

        $https = \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER);

        return ($https ? 'https' : 'http') . '://' . $host;
    }

    /**
     * Выполнить миграции внутри PHP — без exec() и консоли.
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

        $dir = $this->root . '/db/migrations';
        if (!is_dir($dir)) {
            return ['ok' => false, 'output' => 'Не найден каталог db/migrations.'];
        }

        try {
            $pdo = new \PDO(
                'mysql:host=' . ($db['DB_HOST'] ?? 'localhost')
                . ';port=' . (int) ($db['DB_PORT'] ?? 3306)
                . ';dbname=' . ($db['DB_NAME'] ?? '')
                . ';charset=utf8mb4',
                (string) ($db['DB_USER'] ?? ''),
                (string) ($db['DB_PASS'] ?? ''),
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );

            $runner = new \App\Models\HlebMigrationAdapter();
            $applied = $runner->run($pdo, $dir, 'migrations');
            $legacyMigrator = new \App\Services\System\LegacyDataMigrator($pdo);
            $legacyResult = $legacyMigrator->run();
            $pluginApplied = $this->migratePluginMigrations($pdo);
            $legacyMigrator->importSeriesMeta();

            $output = $applied === [] ? 'Схема уже создана.' : 'Применено: ' . implode(', ', $applied);
            if ($pluginApplied !== []) {
                $output .= ' Плагины: ' . implode(', ', $pluginApplied);
            }
            if ($legacyResult['moderators_kept']) {
                $output .= ' Настройка moderation.section_moderators повреждена и оставлена без изменений.';
            } elseif ($legacyResult['moderators_skipped'] > 0) {
                $output .= ' Пропущено ссылок при переносе модераторов: ' . $legacyResult['moderators_skipped'] . '.';
            }

            return [
                'ok' => true,
                'output' => $output,
            ];
        } catch (Throwable $e) {
            $this->logFailure('migrate', $e);

            return ['ok' => false, 'output' => 'Не удалось применить миграции. Подробности — в storage/logs/install.log.'];
        }
    }

    /**
     * Применить миграции всех установленных в проекте плагинов.
     *
     * Нужно до включения встроенных плагинов при чистой установке и повторно
     * для уже работающих сайтов: `php console migrate` догонит пропущенные
     * таблицы, не требуя переактивации плагина.
     *
     * @return list<string>
     */
    private function migratePluginMigrations(\PDO $pdo): array
    {
        $applied = [];

        foreach (glob($this->root . '/plugins/*/migrations', GLOB_ONLYDIR) ?: [] as $dir) {
            $slug = basename(dirname($dir));
            if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
                continue;
            }
            if (!\App\Services\Plugins\PluginManager::isDirectoryCompatible(dirname($dir))
                || \App\Services\Plugins\PluginMigrator::collision($slug, $this->root) !== null
            ) {
                continue;
            }

            $table = \App\Services\Plugins\PluginMigrator::migrationTable($slug);
            $runner = new \App\Models\HlebMigrationAdapter();
            foreach ($runner->run($pdo, $dir, $table) as $name) {
                $applied[] = $slug . ':' . (string) $name;
            }
        }

        return $applied;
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
        if (strlen($siteDescription) > 65535) {
            return ['ok' => false, 'error' => 'Описание сайта: не больше 65 535 байт.'];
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

        $pdo = null;
        try {
            $pdo = $this->pdo();
            $pdo->beginTransaction();

            // Повторная установка не должна создавать второго администратора,
            // даже если отметка installed.lock пропала.
            $existing = $pdo->query("SELECT `id`, `email` FROM `users` WHERE `role` = 'admin' ORDER BY `id` ASC LIMIT 1");
            $existingAdmin = $existing !== false ? $existing->fetch(\PDO::FETCH_ASSOC) : false;
            if (is_array($existingAdmin) && $existingAdmin !== []) {
                if (strcasecmp(trim((string) ($existingAdmin['email'] ?? '')), trim($email)) !== 0) {
                    $pdo->rollBack();

                    return ['ok' => false, 'error' => 'Администратор уже существует — установка завершена.'];
                }

                // Повтор после частичного заполнения: дозаполняем только
                // отсутствующие настройки и не перезаписываем существующие.
                $this->seedSettings($pdo, $siteName, $siteDescription);
                $pdo->commit();

                return ['ok' => true];
            }

            $stmt = $pdo->prepare('SELECT `id` FROM `users` WHERE `email` = ? LIMIT 1');
            $stmt->execute([$email]);
            if ($stmt->fetchColumn()) {
                $pdo->rollBack();

                return ['ok' => false, 'error' => 'Пользователь с таким email уже существует.'];
            }

            $pdo->prepare(
                'INSERT INTO `users` (`username`, `email`, `password`, `role`, `is_active`, `email_verified_at`, `created_at`, `updated_at`)
                 VALUES (?, ?, ?, "admin", 1, NOW(), NOW(), NOW())'
            )->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT)]);

            $this->seedSettings($pdo, $siteName, $siteDescription);
            $pdo->commit();

            return ['ok' => true];
        } catch (Throwable $e) {
            if ($pdo instanceof \PDO && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable) {
                    // Первичная ошибка важнее сбоя отката.
                }
            }
            $this->logFailure('admin.create', $e);

            return ['ok' => false, 'error' => 'Не удалось создать администратора.'];
        }
    }

    /** Детали установки — в лог, пользователю — нейтральный текст. */
    private function logFailure(string $context, \Throwable $e): void
    {
        $line = sprintf(
            "[%s] %s: %s (%s:%d)\n",
            date('Y-m-d H:i:s'),
            $context,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        );

        $dir = $this->root . '/storage/logs';
        if (is_dir($dir) && is_writable($dir)) {
            @file_put_contents($dir . '/install.log', $line, FILE_APPEND | LOCK_EX);
        }

        error_log(trim($line));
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
            // Плагины — расширения: после установки ни один не включён.
            'plugins.enabled' => '[]',
        ];

        $stmt = $pdo->prepare(
            'INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`)
             VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`'
        );

        foreach ($rows as $key => $value) {
            $stmt->execute([$key, $value]);
        }
    }
}
