<?php

declare(strict_types=1);

namespace App\Services\Backup;

use PDO;
use Phar;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Резервная копия: дамп базы, отметка установки и загруженные файлы.
 *
 * В архив всегда входят db.sql, storage/installed.lock (как installed.lock)
 * и файлы public/uploads: без отметки установки восстановленный сайт ушёл бы
 * на мастер установки, а тот не завершается, если администратор уже есть в
 * базе. `.env` содержит секреты (DB_PASS и конфиг) и по умолчанию не
 * включается; параметр $includeEnv добавляет его для переноса сайта на
 * другой сервер. Архив кладётся в storage/backups, старые копии сверх лимита
 * удаляются.
 *
 * Используется командой `php console backup` и ежедневным обслуживанием.
 */
final class BackupService
{
    private readonly S3Storage $s3Storage;

    public function __construct(
        private readonly string $root,
        ?S3Storage $s3Storage = null,
    ) {
        if ($s3Storage === null) {
            $service = \App\Bootstrap\ContainerFactory::getSingleton(S3Storage::class);
            if (!$service instanceof S3Storage) {
                throw new RuntimeException('S3Storage is not configured');
            }
            $s3Storage = $service;
        }
        $this->s3Storage = $s3Storage;
    }

    /**
     * @param bool $includeEnv включить в архив `.env` (installed.lock входит всегда).
     *                         По умолчанию выключено: `.env` содержит секреты и не
     *                         должен попадать в бэкап. Включайте только для переноса
     *                         на другой сервер.
     * @return array{ok:false,error:string}|array{ok:true,path:string,size:int,tables:int,rows:int,files:int,removed:int,s3_attempted:bool,s3_ok:bool,s3_uploaded:?string,s3_removed:int,s3_error:?string}
     */
    public function create(int $keep = 7, bool $includeEnv = false): array
    {
        $dir = $this->root . '/storage/backups';

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'Не удалось создать ' . $dir];
        }

        if (!class_exists(PharData::class)) {
            return ['ok' => false, 'error' => 'Расширение Phar недоступно — архив создать нельзя.'];
        }

        // Дамп пишется рядом с архивом: на хостингах с open_basedir системный
        // /tmp недоступен, и tempnam() оттуда падает с предупреждением.
        $dump = $dir . '/.dump-' . bin2hex(random_bytes(6)) . '.sql';
        if (@touch($dump) === false) {
            return ['ok' => false, 'error' => 'Не удалось создать временный файл для дампа.'];
        }

        try {
            [$tables, $rows] = $this->dumpDatabase($dump);
        } catch (Throwable $e) {
            @unlink($dump);

            return ['ok' => false, 'error' => 'Дамп не сделан: ' . $e->getMessage()];
        }

        // Рабочий путь уникален для каждой операции: даже два запуска в одну
        // секунду не перезапишут и не удалят чужой архив. Итоговое имя с
        // отметкой времени выбирается только при публикации под блокировкой.
        $workBase = '.work-' . bin2hex(random_bytes(8));
        $tarPath = $dir . '/' . $workBase . '.tar';
        $workGzPath = $tarPath . '.gz';

        try {
            $archive = new PharData($tarPath);
            $archive->addFile($dump, 'db.sql');

            if ($includeEnv && is_file($this->root . '/.env')) {
                $archive->addFile($this->root . '/.env', '.env');
            }

            // Отметка установки нужна при восстановлении: без неё сайт уйдёт
            // на мастер, а тот не завершится, если администратор уже есть.
            if (is_file($this->root . '/storage/installed.lock')) {
                $archive->addFile($this->root . '/storage/installed.lock', 'installed.lock');
            }

            $files = $this->collectUploads($this->root . '/public/uploads');
            foreach ($files as $relative => $absolute) {
                $archive->addFile($absolute, $relative);
            }

            $archive->compress(Phar::GZ);
            unset($archive);

            // Проверка до публикации: в готовые архивы попадает только читаемый файл.
            $this->verifyArchive($workGzPath);
        } catch (Throwable $e) {
            @unlink($dump);
            @unlink($tarPath);
            @unlink($workGzPath);

            return ['ok' => false, 'error' => 'Архив не создан: ' . $e->getMessage()];
        }

        @unlink($dump);
        @unlink($tarPath);

        // Публикация и ротация — под общей блокировкой: выбор свободного имени,
        // атомарное переименование готового архива и удаление старых копий не
        // должны пересекаться с другим запуском (ручным, HTTP-cron, командой).
        $lock = @fopen($dir . '/.backup.lock', 'c');
        if ($lock === false) {
            @unlink($workGzPath);

            return ['ok' => false, 'error' => 'Не удалось открыть блокировку бэкапов.'];
        }
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            @unlink($workGzPath);

            return ['ok' => false, 'error' => 'Не удалось получить блокировку бэкапов.'];
        }

        try {
            $base = 'backup-' . date('Ymd-His');
            $suffix = 1;
            while (is_file($dir . '/' . $base . '.tar.gz') || is_file($dir . '/' . $base . '.tar')) {
                $suffix++;
                $base = 'backup-' . date('Ymd-His') . '-' . $suffix;
            }
            $gzPath = $dir . '/' . $base . '.tar.gz';

            if (!@rename($workGzPath, $gzPath)) {
                return ['ok' => false, 'error' => 'Не удалось опубликовать архив ' . $gzPath];
            }

            $removed = $this->prune($dir, max(1, $keep), $gzPath);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($workGzPath);
        }

        // Внешняя копия в S3-совместимое хранилище, если оно настроено.
        // Сбой отправки не должен удалять проверенный локальный архив:
        // оператор увидит ошибку и сможет повторить отправку без нового дампа.
        $s3 = null;
        $s3Attempted = false;
        if ($this->s3Storage->configured() && is_file($gzPath)) {
            $s3Attempted = true;
            $s3 = $this->s3Storage->store($gzPath);
        }

        $s3Ok = !$s3Attempted || (is_array($s3) && $s3['ok']);
        $s3Error = is_array($s3) && ($s3['error'] ?? '') !== '' ? (string) $s3['error'] : null;

        return [
            'ok' => true,
            'path' => $gzPath,
            'size' => is_file($gzPath) ? (int) filesize($gzPath) : 0,
            'tables' => $tables,
            'rows' => $rows,
            'files' => count($files),
            'removed' => $removed,
            's3_attempted' => $s3Attempted,
            's3_ok' => $s3Ok,
            's3_uploaded' => is_array($s3) && $s3['ok'] && ($s3['uploaded'] ?? null) !== null ? $s3['uploaded'] : null,
            's3_removed' => is_array($s3) && $s3['ok'] ? (int) $s3['removed'] : 0,
            's3_error' => $s3Error,
        ];
    }

    /**
     * Повторно отправить уже созданный локальный архив в S3 без нового дампа.
     *
     * @return array{ok:bool,uploaded:?string,removed:int,error?:string}
     */
    public function uploadToS3(string $file): array
    {
        $name = basename($file);
        if (preg_match('/^backup-[A-Za-z0-9._-]+\.tar\.gz$/', $name) !== 1) {
            return ['ok' => false, 'uploaded' => null, 'removed' => 0, 'error' => 'Некорректное имя архива.'];
        }

        $path = $this->root . '/storage/backups/' . $name;
        if (!is_file($path)) {
            return ['ok' => false, 'uploaded' => null, 'removed' => 0, 'error' => 'Локальный архив не найден: ' . $name];
        }

        return $this->s3Storage->store($path);
    }

    /** Проверить, что архив записался на диск и содержит непустой дамп. */
    private function verifyArchive(string $gzPath): void
    {
        if (!is_file($gzPath) || (int) @filesize($gzPath) === 0) {
            throw new RuntimeException('архив не записан на диск');
        }

        $check = new PharData($gzPath);
        if (!isset($check['db.sql'])) {
            throw new RuntimeException('в архиве нет db.sql');
        }
        if ($check['db.sql']->getSize() <= 0) {
            throw new RuntimeException('дамп в архиве пуст');
        }

        unset($check);
    }

    /** Когда сделан последний бэкап (timestamp) или 0. */
    public function lastBackupAt(): int
    {
        $newest = 0;
        foreach (glob($this->root . '/storage/backups/backup-*.tar.gz') ?: [] as $file) {
            $newest = max($newest, (int) filemtime($file));
        }

        return $newest;
    }

    public static function humanSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' МБ';
        }

        return round($bytes / 1024, 1) . ' КБ';
    }

    /**
     * Подключение к базе из .env.
     *
     * Отдельное от фреймворка: сюда идут и дамп, и восстановление, поэтому
     * оно не должно зависеть от текущих настроек приложения и логирования
     * запросов — восстановление прогоняет тысячи INSERT.
     */
    public static function connection(): PDO
    {
        return new PDO(
            'mysql:host=' . (getenv('DB_HOST') ?: 'localhost')
            . ';port=' . (getenv('DB_PORT') ?: '3306')
            . ';dbname=' . (getenv('DB_NAME') ?: '')
            . ';charset=utf8mb4',
            (string) (getenv('DB_USER') === false ? '' : getenv('DB_USER')),
            (string) (getenv('DB_PASS') === false ? '' : getenv('DB_PASS')),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    /** Читать и восстанавливать даты в UTC, не завися от часового пояса сервера. */
    public static function useUtc(PDO $pdo): void
    {
        $pdo->exec("SET time_zone = '+00:00'");
    }

    /** Предел размера одного SQL-пакета для соединения (байты). */
    public static function maxAllowedPacket(PDO $pdo): int
    {
        try {
            $statement = $pdo->query('SELECT @@max_allowed_packet');
            $value = $statement !== false ? (int) $statement->fetchColumn() : 0;
        } catch (Throwable) {
            $value = 0;
        }

        return $value > 0 ? $value : 4 * 1024 * 1024;
    }

    /**
     * @return array{0:int,1:int} [таблиц, строк]
     */
    private function dumpDatabase(string $file): array
    {
        $pdo = self::connection();
        self::useUtc($pdo);
        $packetLimit = self::maxAllowedPacket($pdo);
        $chunkLimit = max(1024, $packetLimit - 1024);

        $fh = fopen($file, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Не удалось открыть файл дампа.');
        }

        // Согласованный снимок InnoDB: таблицы читаются из одного состояния,
        // даже если сайт пишет в базу во время бэкапа.
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        try {
            self::write($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

            $tables = 0;
            $rows = 0;

            $listTables = $pdo->query('SHOW FULL TABLES');
            if ($listTables === false) {
                throw new RuntimeException('Не удалось прочитать список таблиц.');
            }

            foreach ($listTables->fetchAll(PDO::FETCH_NUM) as $table) {
                if (($table[1] ?? '') !== 'BASE TABLE') {
                    continue;
                }

                $name = (string) $table[0];
                $quoted = '`' . str_replace('`', '``', $name) . '`';

                $create = $pdo->query('SHOW CREATE TABLE ' . $quoted);
                if ($create === false) {
                    throw new RuntimeException('Не удалось прочитать структуру таблицы ' . $name . '.');
                }
                $createRow = $create->fetch(PDO::FETCH_NUM);
                if (!is_array($createRow)) {
                    throw new RuntimeException('Пустая структура таблицы ' . $name . '.');
                }
                self::write($fh, 'DROP TABLE IF EXISTS ' . $quoted . ";\n" . $createRow[1] . ";\n\n");

                $columnStatement = $pdo->query('SHOW COLUMNS FROM ' . $quoted);
                if ($columnStatement === false) {
                    throw new RuntimeException('Не удалось прочитать колонки таблицы ' . $name . '.');
                }
                $columnNames = [];
                foreach ($columnStatement->fetchAll(PDO::FETCH_ASSOC) as $column) {
                    $field = (string) ($column['Field'] ?? '');
                    if ($field !== '') {
                        $columnNames[] = '`' . str_replace('`', '``', $field) . '`';
                    }
                }
                if ($columnNames === []) {
                    throw new RuntimeException('Пустой список колонок таблицы ' . $name . '.');
                }
                $columnList = implode(', ', $columnNames);
                $prefix = 'INSERT INTO ' . $quoted . ' (' . $columnList . ') VALUES ';

                $buffer = [];
                $bufferBytes = strlen($prefix);
                $statement = $pdo->query('SELECT ' . $columnList . ' FROM ' . $quoted);
                if ($statement === false) {
                    throw new RuntimeException('Не удалось прочитать таблицу ' . $name . '.');
                }

                while ($row = $statement->fetch()) {
                    $values = [];
                    foreach ($row as $value) {
                        if ($value === null) {
                            $values[] = 'NULL';
                        } elseif (is_int($value) || is_float($value)) {
                            $values[] = (string) $value;
                        } else {
                            $values[] = $pdo->quote((string) $value);
                        }
                    }

                    $tuple = '(' . implode(',', $values) . ')';
                    $tupleBytes = strlen($tuple) + 1;
                    if (strlen($prefix) + $tupleBytes + 2 > $packetLimit) {
                        throw new RuntimeException(
                            'Строка таблицы ' . $name . ' больше допустимого пакета БД (' . $packetLimit . ' байт).'
                        );
                    }
                    if ($buffer !== [] && ($bufferBytes + $tupleBytes > $chunkLimit || count($buffer) >= 100)) {
                        self::write($fh, $prefix . implode(',', $buffer) . ";\n");
                        $buffer = [];
                        $bufferBytes = strlen($prefix);
                    }
                    $buffer[] = $tuple;
                    $bufferBytes += $tupleBytes;
                    $rows++;
                }

                if ($buffer !== []) {
                    self::write($fh, $prefix . implode(',', $buffer) . ";\n");
                }

                self::write($fh, "\n");
                $tables++;
            }

            $pdo->exec('COMMIT');
            self::write($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Откат не удался — важнее исходная ошибка дампа.
            }
            fclose($fh);

            throw $e;
        }

        fclose($fh);

        return [$tables, $rows];
    }

    /** @param resource $fh */
    private static function write($fh, string $data): void
    {
        if (fwrite($fh, $data) !== strlen($data)) {
            throw new RuntimeException('Не удалось записать дамп на диск.');
        }
    }

    /**
     * @return array<string, string>
     */
    private function collectUploads(string $uploadsDir): array
    {
        if (!is_dir($uploadsDir)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($uploadsDir, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $absolute = $file->getPathname();
            $relative = 'uploads/' . str_replace('\\', '/', substr($absolute, strlen($uploadsDir) + 1));
            $files[$relative] = $absolute;
        }

        return $files;
    }

    /**
     * Удалить старые копии сверх лимита. Текущий архив не удаляется никогда:
     * он уже засчитан в $keep; остальные сортируются по времени и номеру копии
     * в пределах секунды (-2 старше/новее без опоры на лексикографию имени).
     */
    private function prune(string $dir, int $keep, string $currentPath): int
    {
        $currentReal = realpath($currentPath) ?: $currentPath;
        $backups = [];
        foreach (glob($dir . '/backup-*.tar.gz') ?: [] as $file) {
            if ((realpath($file) ?: $file) !== $currentReal) {
                $backups[] = $file;
            }
        }

        $suffix = static function (string $file): int {
            return preg_match('/^backup-\d{8}-\d{6}-(\d+)\.tar\.gz$/', basename($file), $m) === 1
                ? (int) $m[1]
                : 1;
        };

        usort($backups, static function (string $a, string $b) use ($suffix): int {
            $byTime = (int) @filemtime($b) <=> (int) @filemtime($a);
            if ($byTime !== 0) {
                return $byTime;
            }
            $bySuffix = $suffix($b) <=> $suffix($a);
            if ($bySuffix !== 0) {
                return $bySuffix;
            }

            return strcmp(basename($b), basename($a));
        });

        $removed = 0;
        // Текущий архив уже занимает одно место из $keep.
        foreach (array_slice($backups, max(0, $keep - 1)) as $file) {
            if (@unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }
}
