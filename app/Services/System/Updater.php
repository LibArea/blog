<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Services\Installer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;
use ZipArchive;

/**
 * Обновление движка из ZIP-архива: проверка, staging, страховочная копия,
 * применение файлов, миграции и откат файлов/базы при ошибке.
 *
 * Защищённые пути (.env, storage/, public/uploads/, .git/) из архива не
 * перезаписываются. Пользовательские плагины и темы, которых нет в архиве,
 * остаются на месте; новые версии файлов заменяются поверх текущих.
 */
final class Updater
{
    public const MAX_BYTES = 60 * 1024 * 1024;

    public const MAX_FILES = 20000;

    public const MAX_UNPACKED_BYTES = 300 * 1024 * 1024;

    private const PROTECTED_FILES = [
        '.env',
        '.env.local',
        '.env.production',
        '.env.development',
        'storage/installed.lock',
    ];

    private const PROTECTED_PREFIXES = [
        '.git/',
        'storage/',
        'public/uploads/',
        'node_modules/',
        '.phpunit.cache/',
    ];

    public function __construct(private readonly string $root)
    {
    }

    /**
     * @return array{
     *   ok:bool,
     *   error:string,
     *   from:string,
     *   to:string,
     *   files:int,
     *   backup:string,
     *   migrations:string,
     *   rolled_back:bool
     * }
     */
    public function update(string $zipPath): array
    {
        if (!class_exists(ZipArchive::class)) {
            return $this->result(false, 'Расширение zip недоступно — обновление невозможно.');
        }

        if (!is_file($zipPath) || !is_readable($zipPath)) {
            return $this->result(false, 'Архив обновления не найден или недоступен.');
        }

        $size = (int) filesize($zipPath);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            return $this->result(false, 'Архив обновления пуст или больше допустимого размера.');
        }

        $updatesDir = $this->updatesDir();
        if ($updatesDir === null) {
            return $this->result(false, 'Каталог storage/updates недоступен для записи.');
        }

        $lock = $this->acquireLock($updatesDir);
        if ($lock === null) {
            return $this->result(false, 'Обновление уже выполняется. Повторите позже.');
        }

        $token = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $work = $updatesDir . '/stage-' . $token;
        $rollbackDir = $updatesDir . '/rollback-' . $token;
        $backupName = '';
        $filesApplied = false;
        $migrationStarted = false;
        $preserveRollback = false;
        $writeGateHeld = false;
        $tablesBefore = [];

        try {
            $zip = new ZipArchive();
            if ($zip->open($zipPath) !== true) {
                return $this->result(false, 'Не удалось открыть ZIP-архив.');
            }
            try {
                $inspected = $this->inspect($zip);
            } finally {
                $zip->close();
            }

            if ($inspected['error'] !== null) {
                return $this->result(false, $inspected['error']);
            }

            $next = $inspected['version'];
            $current = Version::current();
            if ($current !== '0.0.0' && version_compare($next, $current, '<')) {
                return $this->result(false, sprintf(
                    'Версия в архиве (%s) старше установленной (%s).',
                    $next,
                    $current
                ));
            }

            if (!@mkdir($work, 0775, true) && !is_dir($work)) {
                return $this->result(false, 'Не удалось создать каталог для staging.');
            }

            $zip = new ZipArchive();
            if ($zip->open($zipPath) !== true) {
                return $this->result(false, 'Не удалось повторно открыть ZIP-архив.');
            }
            try {
                if (!$zip->extractTo($work)) {
                    return $this->result(false, 'Не удалось распаковать архив обновления.');
                }
            } finally {
                $zip->close();
            }

            $source = $inspected['root'] !== '' ? $work . '/' . $inspected['root'] : $work;
            if (!is_file($source . '/VERSION')) {
                return $this->result(false, 'В архиве нет файла VERSION в ожидаемом корне.');
            }

            $collected = $this->collectFiles($source);
            if ($collected['error'] !== null) {
                return $this->result(false, $collected['error']);
            }
            $files = $collected['files'];

            foreach (['app', 'bin', 'config', 'db', 'public/index.php', 'routes/map.php'] as $required) {
                if (!file_exists($source . '/' . $required)) {
                    return $this->result(false, 'Архив не похож на релиз движка: нет ' . $required . '.');
                }
            }

            if (!WriteGate::acquireExclusive($this->root, 60)) {
                return $this->result(false, 'База занята другой операцией обновления или восстановления.');
            }
            $writeGateHeld = true;
            $tablesBefore = $this->databaseTables();
            if ($tablesBefore === null) {
                return $this->result(false, 'Не удалось прочитать список таблиц базы перед обновлением.');
            }

            $backup = (new BackupService($this->root))->create(9999);
            if (!$backup['ok']) {
                return $this->result(false, 'Страховочная копия не создана, обновление отменено: ' . $backup['error']);
            }
            $backupName = basename($backup['path']);

            // Откат обязан уметь прочитать страховочную копию: если дамп
            // слишком большой для RestoreService, файлы менять нельзя.
            $preflight = (new RestoreService($this->root))->preflight($backupName);
            if ($preflight !== null) {
                return $this->result(
                    false,
                    'Страховочная копия не может быть восстановлена автоматически, обновление отменено: ' . $preflight,
                    $current,
                    $next,
                    $backupName
                );
            }

            $applied = $this->applyFiles($source, $files, $rollbackDir);
            if (!$applied['ok']) {
                $filesBack = $this->rollbackFiles($rollbackDir);
                $preserveRollback = !$filesBack;

                return $this->result(
                    false,
                    'Не удалось записать файлы: ' . $applied['error']
                        . ($filesBack
                            ? ' Изменённые файлы возвращены.'
                            : ' Не все файлы удалось вернуть. Копии старых файлов сохранены в ' . $this->relativeRollbackDir($rollbackDir) . '.'),
                    $current,
                    $next,
                    $backupName,
                    $filesBack
                );
            }
            $filesApplied = true;

            if (trim((string) @file_get_contents($this->root . '/VERSION')) !== $next) {
                $filesBack = $this->rollbackFiles($rollbackDir);
                $preserveRollback = !$filesBack;

                return $this->result(
                    false,
                    'После копирования версия VERSION не совпала с архивом.'
                        . ($filesBack
                            ? ' Файлы возвращены.'
                            : ' Не все файлы удалось вернуть. Копии старых файлов сохранены в ' . $this->relativeRollbackDir($rollbackDir) . '.'),
                    $current,
                    $next,
                    $backupName,
                    $filesBack
                );
            }

            $migrationStarted = true;
            $migration = (new Installer($this->root))->migrate();
            $migrationOk = $migration['ok'];
            $output = $migration['output'];

            if ($migrationOk) {
                $pending = (new SchemaStatus($this->root))->pending()['pending'];
                if ($pending !== []) {
                    $migrationOk = false;
                    $output .= ' Остались неприменённые миграции: ' . count($pending) . '.';
                }
            }

            if (!$migrationOk) {
                $dbBack = $this->rollbackDatabase($backupName, $tablesBefore);
                $filesBack = $this->rollbackFiles($rollbackDir);
                $preserveRollback = !$dbBack || !$filesBack;
                CacheCleaner::clear(true);
                $this->resetOpCache();

                $message = 'Миграции не выполнены: ' . ($output !== '' ? $output : 'неизвестная ошибка')
                    . ($dbBack ? ' База восстановлена из страховочной копии.' : ' Автоматически восстановить базу не удалось — используйте ' . $backupName . '.')
                    . ($filesBack
                        ? ' Файлы возвращены.'
                        : ' Файлы вернуть не удалось полностью. Копии старых файлов сохранены в ' . $this->relativeRollbackDir($rollbackDir) . '.');

                return $this->result(false, $message, $current, $next, $backupName, $dbBack && $filesBack);
            }

            CacheCleaner::clear(true);
            $this->resetOpCache();

            return $this->result(
                true,
                '',
                $current,
                $next,
                $backupName,
                false,
                count($files),
                $output
            );
        } catch (Throwable $e) {
            $filesBack = $filesApplied ? $this->rollbackFiles($rollbackDir) : true;
            $dbBack = true;
            if ($migrationStarted && $backupName !== '') {
                $dbBack = $this->rollbackDatabase($backupName, $tablesBefore);
            }
            $preserveRollback = !$filesBack || !$dbBack;

            $notes = '';
            if (!$filesBack) {
                $notes .= ' Файлы вернуть не удалось полностью. Копии старых файлов сохранены в ' . $this->relativeRollbackDir($rollbackDir) . '.';
            }
            if (!$dbBack) {
                $notes .= ' Автоматически восстановить базу не удалось — используйте ' . $backupName . '.';
            }

            return $this->result(
                false,
                'Ошибка обновления: ' . $e->getMessage() . $notes,
                '',
                '',
                $backupName,
                $filesBack && $dbBack
            );
        } finally {
            if ($writeGateHeld) {
                WriteGate::releaseExclusive();
            }
            $this->cleanupUpdateArtifacts($work, $rollbackDir, $preserveRollback);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return array{root:string,version:string,error:?string}
     */
    private function inspect(ZipArchive $zip): array
    {
        if ($zip->numFiles === 0 || $zip->numFiles > self::MAX_FILES) {
            return ['root' => '', 'version' => '', 'error' => 'Архив пуст или содержит слишком много файлов.'];
        }

        $firstRoot = null;
        $mixedRoot = false;
        $topLevelFile = false;
        $totalBytes = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));

            if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/')
                || preg_match('#^[A-Za-z]:#', $name) === 1
                || preg_match('#(^|/)\.\.(/|$)#', $name) === 1) {
                return ['root' => '', 'version' => '', 'error' => 'Архив содержит недопустимый путь.'];
            }

            $trimmed = trim($name, '/');
            if ($trimmed === '') {
                continue;
            }

            $parts = explode('/', $trimmed);
            if (($parts[0] ?? '') === '__MACOSX' || end($parts) === '.DS_Store') {
                continue;
            }

            $stat = $zip->statIndex($i);
            $totalBytes += max(0, (int) ($stat['size'] ?? 0));
            if ($totalBytes > self::MAX_UNPACKED_BYTES) {
                return ['root' => '', 'version' => '', 'error' => 'Распакованный архив слишком большой.'];
            }

            $isDir = str_ends_with($name, '/');
            $first = $parts[0];
            if ($firstRoot === null) {
                $firstRoot = $first;
            } elseif ($firstRoot !== $first) {
                $mixedRoot = true;
            }
            if (!$isDir && count($parts) === 1) {
                $topLevelFile = true;
            }
        }

        $root = '';
        if (!$mixedRoot && !$topLevelFile && $firstRoot !== null) {
            $root = $firstRoot;
        }

        $version = '';
        $versionIndex = $root !== '' ? $root . '/VERSION' : 'VERSION';
        $content = $zip->getFromName($versionIndex);
        if (is_string($content)) {
            $version = trim($content);
        }
        if ($version === '' || preg_match('/^\d+\.\d+\.\d+(?:[.-][0-9A-Za-z]+)*$/', $version) !== 1) {
            return ['root' => '', 'version' => '', 'error' => 'В архиве не найден корректный файл VERSION.'];
        }

        return ['root' => $root, 'version' => $version, 'error' => null];
    }

    /**
     * @return array{files:array<int,string>,error:?string}
     */
    private function collectFiles(string $source): array
    {
        $files = [];
        $totalBytes = 0;
        $count = 0;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $count++;
            if ($count > self::MAX_FILES) {
                return ['files' => [], 'error' => 'Распакованный архив содержит слишком много файлов.'];
            }

            $absolute = str_replace('\\', '/', $file->getPathname());
            $relative = ltrim(substr($absolute, strlen(rtrim(str_replace('\\', '/', $source), '/'))), '/');

            if ($relative === '' || str_contains($relative, "\0")
                || preg_match('#(^|/)\.\.(/|$)#', $relative) === 1) {
                return ['files' => [], 'error' => 'Архив содержит недопустимый путь.'];
            }
            if (str_starts_with($relative, '__MACOSX/') || basename($relative) === '.DS_Store') {
                continue;
            }

            $totalBytes += (int) $file->getSize();
            if ($totalBytes > self::MAX_UNPACKED_BYTES) {
                return ['files' => [], 'error' => 'Распакованный архив слишком большой.'];
            }

            if ($this->isProtected($relative)) {
                continue;
            }

            $files[] = $relative;
        }

        sort($files);

        return ['files' => $files, 'error' => null];
    }

    /**
     * @param array<int, string> $files
     * @return array{ok:bool,error:string}
     */
    private function applyFiles(string $source, array $files, string $rollbackDir): array
    {
        if (!@mkdir($rollbackDir, 0700, true) && !is_dir($rollbackDir)) {
            return ['ok' => false, 'error' => 'не удалось создать каталог отката'];
        }

        foreach ($files as $relative) {
            $from = $source . '/' . $relative;
            $to = $this->root . '/' . $relative;
            $dir = dirname($to);

            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                return ['ok' => false, 'error' => 'не удалось создать каталог ' . $dir];
            }
            if (is_link($to)) {
                return ['ok' => false, 'error' => 'цель является символической ссылкой: ' . $relative];
            }
            if (is_dir($to)) {
                return ['ok' => false, 'error' => 'на месте файла находится каталог: ' . $relative];
            }

            if (is_file($to)) {
                $backupFile = $rollbackDir . '/' . $relative;
                $backupDir = dirname($backupFile);
                if (!is_dir($backupDir) && !@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
                    return ['ok' => false, 'error' => 'не удалось подготовить откат для ' . $relative];
                }
                if (!@copy($to, $backupFile)) {
                    return ['ok' => false, 'error' => 'не удалось сохранить копию ' . $relative];
                }
            } else {
                $createdLog = $rollbackDir . '/.created';
                if (@file_put_contents($createdLog, $relative . "\n", FILE_APPEND) === false) {
                    return ['ok' => false, 'error' => 'не удалось сохранить список новых файлов'];
                }
            }

            if (!@copy($from, $to)) {
                return ['ok' => false, 'error' => 'не удалось записать ' . $relative];
            }
        }

        return ['ok' => true, 'error' => ''];
    }

    private function rollbackFiles(string $rollbackDir): bool
    {
        if (!is_dir($rollbackDir)) {
            return true;
        }

        $ok = true;
        $created = $rollbackDir . '/.created';
        if (is_file($created)) {
            foreach (file($created, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $relative) {
                $relative = trim($relative);
                if ($relative === '' || $this->isProtected($relative)) {
                    continue;
                }
                $path = $this->root . '/' . $relative;
                if (is_file($path) && !@unlink($path)) {
                    $ok = false;
                }
            }
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rollbackDir, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $rollbackBase = rtrim(str_replace('\\', '/', $rollbackDir), '/') . '/';
        foreach ($iterator as $file) {
            $absolute = str_replace('\\', '/', $file->getPathname());
            if (!$file->isFile() || $absolute === $created) {
                continue;
            }
            $relative = ltrim(substr($absolute, strlen($rollbackBase)), '/');
            if ($relative === '' || $this->isProtected($relative)) {
                continue;
            }

            $to = $this->root . '/' . $relative;
            $dir = dirname($to);
            if ((!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) || !@copy($file->getPathname(), $to)) {
                $ok = false;
            }
        }

        return $ok;
    }

    /** @return list<string>|null */
    private function databaseTables(): ?array
    {
        try {
            $statement = BackupService::connection()
                ->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
            if ($statement === false) {
                return null;
            }
            $rows = $statement->fetchAll(\PDO::FETCH_COLUMN);
        } catch (Throwable) {
            return null;
        }

        return array_values(array_map('strval', (array) $rows));
    }

    /**
     * @param list<string>|null $tablesBefore
     */
    private function rollbackDatabase(string $backupName, ?array $tablesBefore = null): bool
    {
        if ($backupName === '') {
            return false;
        }

        try {
            $result = (new RestoreService($this->root))->restore($backupName, false, false, false, false, false);
            if (empty($result['ok'])) {
                return false;
            }
            if ($tablesBefore === null) {
                return true;
            }

            $current = $this->databaseTables();
            if ($current === null) {
                return false;
            }
            $extra = array_values(array_diff($current, $tablesBefore));
            if ($extra !== []) {
                $pdo = BackupService::connection();
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                try {
                    foreach ($extra as $table) {
                        $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
                    }
                } finally {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                }
            }

            $after = $this->databaseTables();
            if ($after === null) {
                return false;
            }

            return array_diff($tablesBefore, $after) === [] && array_diff($after, $tablesBefore) === [];
        } catch (Throwable) {
            return false;
        }
    }

    /** Относительный путь к сохранённому каталогу отката для сообщения об ошибке. */
    private function relativeRollbackDir(string $rollbackDir): string
    {
        $root = rtrim(str_replace('\\', '/', $this->root), '/') . '/';

        return ltrim(substr(str_replace('\\', '/', $rollbackDir), strlen($root)), '/');
    }

    private function isProtected(string $relative): bool
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');

        if ($relative === '' || in_array($relative, self::PROTECTED_FILES, true)) {
            return true;
        }

        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function updatesDir(): ?string
    {
        $dir = $this->root . '/storage/updates';

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }

        return is_writable($dir) ? $dir : null;
    }

    /** @return resource|null */
    private function acquireLock(string $dir)
    {
        $handle = @fopen($dir . '/update.lock', 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** Убрать staging и каталог отката, если откат не провалился. */
    private function cleanupUpdateArtifacts(string $work, string $rollbackDir, bool $preserveRollback): void
    {
        $this->removeTree($work);
        if (!$preserveRollback) {
            $this->removeTree($rollbackDir);
        }
    }

    private function removeTree(string $path): void
    {
        // На Windows файл или каталог может недолго удерживаться системой
        // (антивирус, индексатор) сразу после записи/закрытия: несколько
        // коротких повторов надёжнее одного молчаливого @unlink/@rmdir.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if ($this->removeTreeOnce($path)) {
                return;
            }
            clearstatcache(true, $path);
            usleep(10000 * ($attempt + 1));
        }
    }

    private function removeTreeOnce(string $path): bool
    {
        if (is_link($path) || is_file($path)) {
            if (@unlink($path)) {
                return true;
            }
            clearstatcache(true, $path);

            return !file_exists($path) && !is_link($path);
        }
        if (!is_dir($path)) {
            return true;
        }

        // scandir() закрывает дескриптор каталога перед возвратом; это важно
        // на Windows, где открытый итератор мешает rmdir().
        foreach (@scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!$this->removeTreeOnce($path . DIRECTORY_SEPARATOR . $entry)) {
                return false;
            }
        }

        if (@rmdir($path)) {
            return true;
        }
        clearstatcache(true, $path);

        return !is_dir($path);
    }

    private function resetOpCache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /**
     * @return array{
     *   ok:bool,
     *   error:string,
     *   from:string,
     *   to:string,
     *   files:int,
     *   backup:string,
     *   migrations:string,
     *   rolled_back:bool
     * }
     */
    private function result(
        bool $ok,
        string $error,
        string $from = '',
        string $to = '',
        string $backup = '',
        bool $rolledBack = false,
        int $files = 0,
        string $migrations = ''
    ): array {
        return [
            'ok' => $ok,
            'error' => $error,
            'from' => $from,
            'to' => $to,
            'files' => $files,
            'backup' => $backup,
            'migrations' => $migrations,
            'rolled_back' => $rolledBack,
        ];
    }
}
