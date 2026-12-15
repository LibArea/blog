<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Models\Db;
use App\Models\Settings;
use App\Services\I18n\TranslatorService;
use Throwable;

/**
 * Проверки готовности сайта к работе в интернете.
 *
 * Один набор проверок используется и командой `php console doctor`,
 * и страницей «Состояние» в админке.
 */
final class Readiness
{
    private string $root;

    public function __construct()
    {
        $this->root = dirname(__DIR__, 3);
    }

    /**
     * @return list<array{key:string,label:string,ok:bool,severity:string,hint:string}>
     */
    public function checks(): array
    {
        $checks = [];

        $checks[] = $this->item('php', version_compare(PHP_VERSION, '8.2.0', '>='), 'error', [
            'version' => PHP_VERSION,
        ]);

        $required = ['pdo_mysql', 'mbstring', 'gd', 'fileinfo', 'exif'];
        $missing = array_values(array_filter($required, static fn (string $ext): bool => !extension_loaded($ext)));
        $checks[] = $this->item('extensions', $missing === [], 'error', [
            'missing' => implode(', ', $missing),
        ]);

        $checks[] = $this->item('installed', is_file($this->root . '/storage/installed.lock'), 'error');

        $checks[] = $this->item('schema', $this->schemaReady(), 'error');

        $debugOn = filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOL);
        $checks[] = $this->item('debug', !$debugOn, 'error');

        [$keyOk, $keySeverity, $keyHint] = $this->appKeyState();
        $checks[] = $this->item('app_key', $keyOk, $keySeverity, [], $keyHint);

        [$urlOk, $urlParams] = $this->appUrlState();
        $checks[] = $this->item('app_url', $urlOk, 'warning', $urlParams);

        $checks[] = $this->item('https', $this->isHttps(), 'warning');

        $checks[] = $this->item('install_file', !is_file($this->root . '/public/install.php'), 'warning');

        $demoUsers = $this->demoUsersCount();
        $checks[] = $this->item('demo_users', $demoUsers === 0, 'warning', ['count' => $demoUsers]);

        $notWritable = $this->notWritablePaths();
        $checks[] = $this->item('writable', $notWritable === [], 'error', [
            'paths' => implode(', ', $notWritable),
        ]);

        $checks[] = $this->item('backup', $this->hasFreshBackup(), 'warning');

        $maintenanceAge = $this->maintenanceAgeDays();
        $checks[] = $this->item('cron', $maintenanceAge >= 0 && $maintenanceAge <= 2, 'warning', [
            'days' => $maintenanceAge < 0 ? '—' : (string) $maintenanceAge,
        ]);

        $stuck = $this->outboxStuckCount();
        $checks[] = $this->item('outbox', $stuck === 0, 'warning', ['count' => $stuck]);

        $checks[] = $this->item('maintenance', !$this->flag('service.maintenance'), 'warning');

        $checks[] = $this->item('demo_mode', !$this->flag('service.demo'), 'warning');

        return $checks;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{key:string,label:string,ok:bool,severity:string,hint:string}
     */
    private function item(string $key, bool $ok, string $severity, array $params = [], ?string $hintKey = null): array
    {
        $t = static fn (string $name, array $replace = []): string => TranslatorService::instance()->t($name, $replace);

        return [
            'key' => $key,
            'label' => $t('status.check_' . $key, $params),
            'ok' => $ok,
            'severity' => $severity,
            'hint' => $ok ? '' : $t($hintKey ?? 'status.hint_' . $key, $params),
        ];
    }

    private function schemaReady(): bool
    {
        try {
            foreach (['users', 'settings', 'posts'] as $table) {
                $found = Db::run("SHOW TABLES LIKE '" . $table . "'")->fetchColumn();
                if ($found === false) {
                    return false;
                }
            }

            // Ожидаемая версия схемы: все файлы миграций применены.
            $status = (new \App\Services\System\SchemaStatus($this->root))->pending();

            return $status['ok'] && $status['pending'] === [];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{0:bool,1:string,2:string} [в порядке, важность, ключ подсказки]
     */
    private function appKeyState(): array
    {
        $fromEnv = trim((string) (getenv('APP_KEY') ?: ''));
        if (strlen($fromEnv) >= 32) {
            return [true, 'error', ''];
        }

        $file = $this->root . '/storage/keys/app.key';

        if (is_file($file)) {
            $stored = trim((string) @file_get_contents($file));

            if (strlen($stored) < 32) {
                return [false, 'error', 'status.hint_app_key_broken'];
            }

            return [false, 'warning', 'status.hint_app_key_file'];
        }

        // Ключа нет: он будет создан при первом запросе. Если каталог недоступен
        // для записи, ключ не сохранится и подписи будут ломаться каждый запрос.
        $dir = $this->root . '/storage/keys';
        $writable = is_dir($dir) ? is_writable($dir) : is_writable(dirname($dir));

        if (!$writable || \App\Services\Security\SigningKey::persistFailed()) {
            return [false, 'error', 'status.hint_app_key_unwritable'];
        }

        return [false, 'error', 'status.hint_app_key_missing'];
    }

    /**
     * @return array{0:bool,1:array<string,string>}
     */
    private function appUrlState(): array
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $appUrl = trim((string) (getenv('APP_URL') ?: ''));

        // В консоли заголовка нет — сравнивать не с чем.
        if ($host === '' || $appUrl === '') {
            return [true, []];
        }

        $appHost = (string) (parse_url($appUrl, PHP_URL_HOST) ?: '');

        return [
            strcasecmp($appHost, preg_replace('/:\d+$/', '', $host) ?: '') === 0,
            ['app_url' => $appUrl, 'host' => $host],
        ];
    }

    private function isHttps(): bool
    {
        // В консоли заголовков запроса нет — смотрим на схему в APP_URL.
        if (($_SERVER['HTTP_HOST'] ?? '') === '') {
            $appUrl = trim((string) (getenv('APP_URL') ?: ''));

            return $appUrl === '' || str_starts_with(strtolower($appUrl), 'https://');
        }

        return \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER);
    }

    private function demoUsersCount(): int
    {
        try {
            return (int) Db::run(
                "SELECT COUNT(*) FROM `users` WHERE `deleted_at` IS NULL AND `email` LIKE '%@example.com'"
            )->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @return list<string>
     */
    private function notWritablePaths(): array
    {
        $paths = [
            'storage' => $this->root . '/storage',
            'storage/cache' => $this->root . '/storage/cache',
            'public/uploads' => $this->root . '/public/uploads',
        ];

        $result = [];
        foreach ($paths as $label => $path) {
            if (!is_dir($path) || !is_writable($path)) {
                $result[] = $label;
            }
        }

        return $result;
    }

    private function hasFreshBackup(): bool
    {
        $files = glob($this->root . '/storage/backups/backup-*.tar.gz') ?: [];
        if ($files === []) {
            return false;
        }

        $newest = 0;
        foreach ($files as $file) {
            $newest = max($newest, (int) filemtime($file));
        }

        return $newest >= time() - 7 * 86400;
    }

    /** Сколько дней назад выполнялось обслуживание (-1 — ни разу). */
    private function maintenanceAgeDays(): int
    {
        $stamp = $this->root . '/storage/cache/maintenance.at';
        if (!is_file($stamp)) {
            return -1;
        }

        return (int) floor((time() - (int) filemtime($stamp)) / 86400);
    }

    /** Сколько задач webmention исчерпали попытки. */
    private function outboxStuckCount(): int
    {
        try {
            return \App\Models\Webmention::outboxStuckCount();
        } catch (Throwable) {
            return 0;
        }
    }

    private function flag(string $key): bool
    {
        try {
            return Settings::flag($key);
        } catch (Throwable) {
            return false;
        }
    }
}
