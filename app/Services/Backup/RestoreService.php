<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Services\System\CacheCleaner;
use App\Services\System\WriteGate;
use PharData;
use RuntimeException;
use Throwable;

/**
 * Восстановление сайта из архива BackupService.
 *
 * Архив содержит db.sql, installed.lock и файлы uploads. Отметка установки
 * возвращается в storage/ всегда (если есть в архиве), а `.env` — только с
 * параметром $withEnv. Порядок такой:
 *   1. копия архива во временный файл (чтобы авто-бэкап не удалил источник);
 *   2. страховочный бэкап текущего состояния — без него restore не начинается;
 *   3. дамп базы;
 *   4. файлы uploads и отметка установки;
 *   5. сброс кэша.
 *
 * Если дамп упал с ошибкой, текущее состояние возвращается из страховочной
 * копии: наполовину восстановленная база хуже, чем отказ от восстановления.
 */
final class RestoreService
{
    /** Дамп больше этого размера не грузим в память — нужен mysql из консоли. */
    private const MAX_DUMP_BYTES = 33_554_432;

    public function __construct(private readonly string $root)
    {
    }

    /**
     * Проверить, что архив можно прочитать и восстановить автоматическим
     * откатом: файл есть в storage/backups, архиву доступен db.sql, его
     * размер укладывается в лимит памяти. Возвращает текст ошибки или null.
     */
    public function preflight(string $file): ?string
    {
        $source = $this->resolveArchive($file);
        if ($source === null) {
            return 'архив не найден в storage/backups: ' . basename($file);
        }

        if (!class_exists(PharData::class)) {
            return 'расширение Phar недоступно — архив не прочитать';
        }

        $working = $this->copyToTemp($source);
        if ($working === null) {
            return 'не удалось подготовить архив к восстановлению';
        }

        try {
            $archive = new PharData($working);
            if (!isset($archive['db.sql'])) {
                return 'в архиве нет db.sql';
            }

            $size = (int) $archive['db.sql']->getSize();
            if ($size <= 0) {
                return 'db.sql в архиве пуст или недоступен';
            }
            if ($size > self::MAX_DUMP_BYTES) {
                return 'дамп больше 32 МБ — автоматическое восстановление невозможно';
            }

            return null;
        } catch (Throwable $e) {
            return 'архив повреждён: ' . $e->getMessage();
        } finally {
            unset($archive);
            @unlink($working);
        }
    }

    /**
     * Восстановление с общим exclusive-запретом записи на время снимка и подмены БД.
     *
     * @param bool $withEnv вернуть ещё .env
     * @param bool $uploads распаковывать файлы из архива
     * @param bool $rollback откатываться на страховочную копию при ошибке дампа
     * @param bool $allowMissingLock внутренний откат: до восстановления отметки могло не быть
     * @param bool $createSafety создавать ли новую страховочную копию
     * @return array{ok:false,error:string}|array{ok:true,file:string,statements:int,uploads:int,safety:string,rolled_back:bool}
     */
    public function restore(
        string $file,
        bool $withEnv = false,
        bool $uploads = true,
        bool $rollback = true,
        bool $allowMissingLock = false,
        bool $createSafety = true
    ): array {
        if (!WriteGate::acquireExclusive($this->root, 60)) {
            return ['ok' => false, 'error' => 'База сейчас обновляется или восстанавливается. Повторите позже.'];
        }
        try {
            return $this->restoreInternal($file, $withEnv, $uploads, $rollback, $allowMissingLock, $createSafety);
        } finally {
            WriteGate::releaseExclusive();
        }
    }

    /**
     * @param bool $withEnv вернуть ещё .env (по умолчанию нет: на другом
     *                      хостинге он сломает подключение к базе);
     *                      installed.lock восстанавливается всегда
     * @param bool $uploads распаковывать файлы из архива
     * @param bool $rollback откатываться на страховочную копию при ошибке дампа
     * @param bool $allowMissingLock внутренний откат: до восстановления отметки могло не быть
     * @param bool $createSafety создавать ли новую страховочную копию (внутренний откат её не создаёт)
     * @return array{ok:false,error:string}|array{ok:true,file:string,statements:int,uploads:int,safety:string,rolled_back:bool}
     */
    private function restoreInternal(
        string $file,
        bool $withEnv = false,
        bool $uploads = true,
        bool $rollback = true,
        bool $allowMissingLock = false,
        bool $createSafety = true
    ): array {
        $source = $this->resolveArchive($file);
        if ($source === null) {
            return ['ok' => false, 'error' => 'Архив не найден в storage/backups: ' . basename($file)];
        }

        if (!class_exists(PharData::class)) {
            return ['ok' => false, 'error' => 'Расширение Phar недоступно — архив не прочитать.'];
        }

        // Авто-бэкап чистит старые копии по лимиту и мог бы удалить сам источник.
        $working = $this->copyToTemp($source);
        if ($working === null) {
            return ['ok' => false, 'error' => 'Не удалось подготовить архив к восстановлению.'];
        }

        try {
            $archive = new PharData($working);
        } catch (Throwable $e) {
            @unlink($working);

            return ['ok' => false, 'error' => 'Архив повреждён: ' . $e->getMessage()];
        }

        if (!isset($archive['db.sql'])) {
            @unlink($working);

            return ['ok' => false, 'error' => 'В архиве нет db.sql — это не копия этого движка.'];
        }

        // Размер распакованного дампа проверяем до чтения в память и до любых
        // изменений в базе: слишком большой файл откажем сразу.
        $dumpSize = (int) $archive['db.sql']->getSize();
        if ($dumpSize <= 0) {
            unset($archive);
            @unlink($working);

            return ['ok' => false, 'error' => 'db.sql в архиве пуст или недоступен.'];
        }
        if ($dumpSize > self::MAX_DUMP_BYTES) {
            unset($archive);
            @unlink($working);

            return ['ok' => false, 'error' => 'дамп больше 32 МБ — восстановите его через mysql из консоли.'];
        }

        // Проверяем содержимое дампа до создания страховочной копии и любых изменений:
        // отклонённый архив не должен менять схему, файлы или очередь бэкапов.
        try {
            $dumpSql = (string) $archive['db.sql']->getContent();
            $operationalPdo = BackupService::connection();
            $statements = self::prepareStatements($dumpSql, $operationalPdo);
        } catch (Throwable $e) {
            unset($archive);
            @unlink($working);

            return ['ok' => false, 'error' => 'Дамп отклонён: ' . $e->getMessage()];
        }

        // Каталог загрузок должен быть доступен до подмены базы.
        if ($uploads) {
            $uploadsDir = $this->root . '/public/uploads';
            if (!is_dir($uploadsDir) && (file_exists($uploadsDir) || !@mkdir($uploadsDir, 0775, true))) {
                unset($archive);
                @unlink($working);

                return ['ok' => false, 'error' => 'каталог public/uploads недоступен — восстановление отменено.'];
            }
        }

        // Конфигурацию и отметку установки готовим заранее: если заменить их
        // нельзя, откажемся до изменения базы и не оставим полусостояние.
        $configPlan = [];
        try {
            $configPlan = $this->stageConfigFiles($working, $withEnv, $allowMissingLock);
        } catch (Throwable $e) {
            unset($archive);
            @unlink($working);

            return ['ok' => false, 'error' => 'Конфигурация не подготовлена, восстановление отменено: ' . $e->getMessage()];
        }

        // Страховочная копия не подчищается лимитом: восстановление не должно
        // удалять чьи-то старые копии ради своей. При $withEnv — обязательно
        // с .env, иначе откат не вернёт прежние настройки. Внутренний откат
        // ($createSafety=false) новую копию не создаёт.
        $safetyPath = '';
        $safetyName = '';
        if ($createSafety) {
            $safety = (new BackupService($this->root))->create(9999, $withEnv);
            if (!$safety['ok']) {
                $this->cleanupStagedConfig($configPlan);
                unset($archive);
                @unlink($working);

                return ['ok' => false, 'error' => 'Страховочная копия не создана, восстановление отменено: ' . $safety['error']];
            }
            $safetyPath = (string) $safety['path'];
            $safetyName = basename($safetyPath);

            // Если текущая база больше предела, откат из страховочной копии не
            // сработает — лучше остановиться до первой операции с таблицами.
            $safetySize = $this->archiveDumpSize($safetyPath);
            if ($safetySize === null || $safetySize <= 0) {
                $this->cleanupStagedConfig($configPlan);
                unset($archive);
                @unlink($working);

                return ['ok' => false, 'error' => 'Страховочная копия не читается, восстановление отменено.'];
            }
            if ($rollback && $safetySize > self::MAX_DUMP_BYTES) {
                $this->cleanupStagedConfig($configPlan);
                unset($archive);
                @unlink($working);

                return [
                    'ok' => false,
                    'error' => 'Текущая база больше 32 МБ: автоматический откат из страховочной копии невозможен, восстановление отменено. '
                        . 'Восстановите дамп вручную через mysql из консоли.',
                ];
            }
        }

        // На время замены данных закрываем публичную часть сайта (режим обслуживания),
        // чтобы посетители не писали в базу между загрузкой и пересозданием таблиц.
        $maintenanceActive = false;
        $maintenanceOriginal = null;
        if ($createSafety) {
            try {
                $stmt = $operationalPdo->query("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'service.maintenance' LIMIT 1");
                $row = $stmt === false ? false : $stmt->fetchColumn();
                $maintenanceOriginal = $row === false ? null : (string) $row;
                $this->writeMaintenance($operationalPdo, '1');
                $maintenanceActive = true;
            } catch (Throwable) {
                $maintenanceActive = false;
            }
        }
        $leaveMaintenance = function () use ($operationalPdo, &$maintenanceActive, $maintenanceOriginal): void {
            if (!$maintenanceActive) {
                return;
            }
            $maintenanceActive = false;
            try {
                $this->writeMaintenance($operationalPdo, $maintenanceOriginal);
            } catch (Throwable) {
                // Сбой возврата режима обслуживания не должен скрывать результат восстановления.
            }
        };

        $applied = 0;
        try {
            BackupService::useUtc($operationalPdo);
            foreach ($statements as $statement) {
                $operationalPdo->exec($statement);
                $applied++;
            }
        } catch (Throwable $e) {
            $this->cleanupStagedConfig($configPlan);
            @unlink($working);

            $rolledBack = false;
            $rollbackError = '';
            // Откатываем только если изменения в базе уже начались.
            if ($rollback && $applied > 0 && $safetyPath !== '') {
                $rollbackResult = $this->restore($safetyPath, $withEnv, $uploads, false, true, false);
                $rolledBack = $rollbackResult['ok'];
                if (!$rolledBack) {
                    $rollbackError = (string) ($rollbackResult['error'] ?? '');
                }
            }
            $leaveMaintenance();

            $rollbackNote = '';
            if ($rolledBack) {
                $rollbackNote = ' Состояние возвращено из страховочной копии.';
            } elseif ($rollback && $applied > 0 && $safetyPath !== '') {
                $rollbackNote = ' Откат не удался (страховочная копия ' . $safetyName
                    . ($rollbackError !== '' ? ': ' . $rollbackError : '') . '). Восстановите вручную.';
            }

            return ['ok' => false, 'error' => 'Дамп не применён: ' . $e->getMessage() . $rollbackNote];
        }

        $files = 0;
        try {
            if ($uploads) {
                $files = $this->extractUploads($working);
            }

            $this->applyConfigPlan($configPlan);
        } catch (Throwable $e) {
            CacheCleaner::clear(true);
            $this->cleanupStagedConfig($configPlan);
            unset($archive);
            @unlink($working);

            $rolledBack = false;
            $rollbackError = '';
            if ($rollback && $safetyPath !== '') {
                $rollbackResult = $this->restore($safetyPath, $withEnv, $uploads, false, true, false);
                $rolledBack = !empty($rollbackResult['ok']);
                if (!$rolledBack) {
                    $rollbackError = (string) ($rollbackResult['error'] ?? '');
                }
            }
            $leaveMaintenance();

            $rollbackNote = '';
            if ($rolledBack) {
                $rollbackNote = ' Состояние возвращено из страховочной копии.';
            } elseif ($rollback && $safetyPath !== '') {
                $rollbackNote = ' Откат не удался (страховочная копия ' . $safetyName
                    . ($rollbackError !== '' ? ': ' . $rollbackError : '')
                    . '). Повторите восстановление из архива ' . basename($source) . '.';
            }

            return [
                'ok' => false,
                'error' => 'База восстановлена, но файлы восстановлены не полностью: ' . $e->getMessage() . $rollbackNote,
            ];
        }

        // Кэш страниц и шаблонов описывает прежние данные — после подмены базы он неверен.
        CacheCleaner::clear(true);
        $leaveMaintenance();
        $this->cleanupStagedConfig($configPlan);
        unset($archive);
        @unlink($working);

        return [
            'ok' => true,
            'file' => basename($source),
            'statements' => count($statements),
            'uploads' => $files,
            'safety' => $safetyName,
            'rolled_back' => false,
        ];
    }

    /** Проверка и нормализация имени архива: только backup-*.tar.gz внутри storage/backups. */
    private function resolveArchive(string $file): ?string
    {
        $name = basename($file);
        if (!preg_match('/^backup-[A-Za-z0-9._-]+\.tar\.gz$/', $name)) {
            return null;
        }

        $path = $this->root . '/storage/backups/' . $name;

        return is_file($path) ? $path : null;
    }

    /** Копия архива рядом с бэкапами: PharData не любит «чужие» расширения. */
    private function copyToTemp(string $source): ?string
    {
        $target = $this->root . '/storage/backups/.restore-' . bin2hex(random_bytes(6)) . '.tar.gz';

        return @copy($source, $target) ? $target : null;
    }

    /**
     * Разобрать и проверить дамп до выполнения запросов и любых изменений.
     *
     * @return list<string>
     */
    private static function prepareStatements(string $sql, \PDO $pdo): array
    {
        if ($sql === '') {
            throw new RuntimeException('db.sql пуст.');
        }

        if (strlen($sql) > self::MAX_DUMP_BYTES) {
            throw new RuntimeException('дамп больше 32 МБ — восстановите его через mysql из консоли.');
        }

        $statements = self::splitStatements($sql);
        if ($statements === []) {
            throw new RuntimeException('в db.sql не найдено ни одного запроса.');
        }

        self::assertStatementsFit($statements, BackupService::maxAllowedPacket($pdo));

        // Дамп проверяется до выполнения: бэкап из чужого источника
        // не должен управлять учётками, глобальными настройками и файлами.
        self::validateDump($sql, $pdo);

        return $statements;
    }

    /**
     * @param list<string> $statements
     */
    public static function assertStatementsFit(array $statements, int $packetLimit): void
    {
        foreach ($statements as $index => $statement) {
            if (strlen($statement) + 1 > $packetLimit) {
                throw new RuntimeException(
                    'оператор №' . ($index + 1) . ' больше допустимого пакета БД (' . $packetLimit . ' байт) — '
                    . 'восстановление отменено до изменения таблиц.'
                );
            }
        }
    }

    /** Временное включение режима обслуживания на время замены данных. */
    private function writeMaintenance(\PDO $pdo, ?string $value): void
    {
        if ($value === null) {
            $pdo->exec("DELETE FROM `settings` WHERE `setting_key` = 'service.maintenance'");

            return;
        }

        $stmt = $pdo->prepare(
            "INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('service.maintenance', ?)
             ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)"
        );
        $stmt->execute([$value]);
    }

    /** Запрещённые конструкции: не нужны для восстановления данных блога. */
    private const FORBIDDEN = [
        '/^\s*DROP\s+(DATABASE|SCHEMA)\b/i',
        '/^\s*(CREATE|ALTER|DROP|RENAME)\s+USER\b/i',
        '/^\s*SET\s+PASSWORD\b/i',
        '/^\s*(GRANT|REVOKE)\b/i',
        '/^\s*SET\s+(GLOBAL|PERSIST)\b/i',
        '/^\s*LOAD\s+(DATA|XML)\b/i',
        '/\bINTO\s+(OUTFILE|DUMPFILE)\b/i',
        '/^\s*(INSTALL|UNINSTALL)\s+PLUGIN\b/i',
        '/^\s*CREATE\s+(FUNCTION|PROCEDURE|TRIGGER|EVENT)\b/i',
        '/\bSONAME\b/i',
        '/^\s*(USE|CREATE\s+DATABASE)\b/i',
        '/^\s*CALL\b/i',
    ];

    /**
     * Проверить дамп до выполнения: запрещённые операторы и чужие таблицы.
     */
    private static function validateDump(string $sql, \PDO $pdo): void
    {
        $list = $pdo->query('SHOW TABLES');
        if ($list === false) {
            throw new RuntimeException('не удалось прочитать список таблиц базы');
        }

        $allowed = [];
        foreach ($list->fetchAll(\PDO::FETCH_NUM) as $row) {
            $allowed[strtolower((string) $row[0])] = true;
        }

        $statements = self::splitStatements($sql);

        // Таблицы, которые дамп создаёт сам: их может не быть в текущей базе,
        // например при восстановлении после частичного сбоя.
        foreach ($statements as $statement) {
            $trimmed = ltrim($statement);
            if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $trimmed, $match) === 1) {
                $allowed[strtolower($match[1])] = true;
            }
        }

        $index = 0;
        $coreTables = 0;

        foreach ($statements as $statement) {
            $statement = ltrim($statement);
            if ($statement === '') {
                continue;
            }

            $index++;

            // Запрещённые конструкции ищем в структуре SQL, а не в значениях:
            // иначе текст статьи со словом вроде SONAME делает дамп «опасным».
            $structure = self::maskSqlValues($statement);
            foreach (self::FORBIDDEN as $pattern) {
                if (preg_match($pattern, $structure) === 1) {
                    throw new RuntimeException(
                        'оператор №' . $index . ' запрещён при восстановлении: ' . mb_substr($statement, 0, 60)
                    );
                }
            }

            foreach (self::statementTables($statement) as $table) {
                if ($table === 'users' || $table === 'settings') {
                    $coreTables++;
                }

                if (!isset($allowed[$table])) {
                    throw new RuntimeException(
                        'оператор №' . $index . ' меняет неизвестную таблицу `' . $table . '`'
                    );
                }
            }
        }

        if ($coreTables === 0) {
            throw new RuntimeException('db.sql не похож на копию этого движка: нет таблиц users/settings.');
        }
    }

    /**
     * Заменить содержимое строковых литералов и идентификаторов в кавычках
     * пробелами, сохранив структуру оператора для проверки запрещённых слов.
     */
    private static function maskSqlValues(string $sql): string
    {
        $out = '';
        $length = strlen($sql);
        $quote = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($quote !== null) {
                if ($char === '\\' && $quote !== '`') {
                    $out .= '  ';
                    if ($i + 1 < $length) {
                        $out .= ' ';
                        $i++;
                    }
                    continue;
                }
                if ($char === $quote) {
                    if (($sql[$i + 1] ?? '') === $quote) {
                        $out .= '  ';
                        $i++;
                        continue;
                    }
                    $quote = null;
                    $out .= $char;
                    continue;
                }
                $out .= $char === "\n" ? "\n" : ' ';
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $out .= $char;
                continue;
            }

            $out .= $char;
        }

        return $out;
    }

    /**
     * Таблицы, которые меняет оператор (по первому имени после ключевого слова).
     *
     * @return list<string>
     */
    private static function statementTables(string $statement): array
    {
        $patterns = [
            '/^(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`?([A-Za-z0-9_]+)`?/i',
            '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i',
            '/^DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i',
            '/^ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?/i',
            '/^TRUNCATE\s+(?:TABLE\s+)?`?([A-Za-z0-9_]+)`?/i',
            '/^LOCK\s+TABLES\s+`?([A-Za-z0-9_]+)`?/i',
            '/^UPDATE\s+`?([A-Za-z0-9_]+)`?/i',
            '/^DELETE\s+FROM\s+`?([A-Za-z0-9_]+)`?/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $statement, $match) === 1) {
                return [strtolower($match[1])];
            }
        }

        return [];
    }
    /**
     * Разбор SQL на запросы с учётом кавычек и комментариев.
     *
     * Простой explode(';') ломается на точке с запятой внутри строки —
     * а в дампе такие значения встречаются в текстах постов.
     *
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $length = strlen($sql);
        $quote = null;
        $lineComment = false;
        $blockComment = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if ($lineComment) {
                if ($char === "\n") {
                    $lineComment = false;
                    $buffer .= "\n";
                }

                continue;
            }

            if ($blockComment) {
                if ($char === '*' && ($sql[$i + 1] ?? '') === '/') {
                    $blockComment = false;
                    $i++;
                }

                continue;
            }

            if ($quote !== null) {
                $buffer .= $char;

                // Обратный слэш экранирует следующий символ (кроме `identifier`).
                if ($char === '\\' && $quote !== '`') {
                    if ($i + 1 < $length) {
                        $buffer .= $sql[$i + 1];
                        $i++;
                    }

                    continue;
                }

                if ($char === $quote) {
                    // Две одинаковые кавычки подряд — это кавычка внутри строки.
                    if (($sql[$i + 1] ?? '') === $quote) {
                        $buffer .= $sql[$i + 1];
                        $i++;

                        continue;
                    }

                    $quote = null;
                }

                continue;
            }

            if ($char === '-' && ($sql[$i + 1] ?? '') === '-' && in_array($sql[$i + 2] ?? ' ', [' ', "\n", "\t"], true)) {
                $lineComment = true;
                $i++;

                continue;
            }

            if ($char === '#') {
                $lineComment = true;

                continue;
            }

            if ($char === '/' && ($sql[$i + 1] ?? '') === '*') {
                // /*! ... */ — исполняемая директива MySQL (например,
                // WITH PARSER `ngram` в SHOW CREATE TABLE): её нельзя выбрасывать.
                if (($sql[$i + 2] ?? '') === '!') {
                    $end = strpos($sql, '*/', $i + 3);
                    if ($end === false) {
                        $buffer .= substr($sql, $i);
                        break;
                    }
                    $buffer .= substr($sql, $i, $end + 2 - $i);
                    $i = $end + 1;

                    continue;
                }

                $blockComment = true;
                $i++;

                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $buffer .= $char;

                continue;
            }

            if ($char === ';') {
                $statement = trim($buffer);
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = '';

                continue;
            }

            $buffer .= $char;
        }

        $tail = trim($buffer);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    /** Размер db.sql внутри архива без распаковки в память; null — не прочитать. */
    private function archiveDumpSize(string $archivePath): ?int
    {
        try {
            $archive = new PharData($archivePath);
            if (!isset($archive['db.sql'])) {
                unset($archive);

                return null;
            }
            $size = (int) $archive['db.sql']->getSize();
            unset($archive);

            return $size;
        } catch (Throwable $e) {
            error_log('RestoreService::archiveDumpSize: не удалось получить размер db.sql (' . $e->getMessage() . ')');

            return null;
        }
    }

    /** @return int число восстановленных файлов */
    private function extractUploads(string $archivePath): int
    {
        $target = $this->root . '/public/uploads';
        if (!is_dir($target) && !@mkdir($target, 0775, true) && !is_dir($target)) {
            throw new RuntimeException('не удалось создать каталог ' . $target);
        }

        $archive = new PharData($archivePath);
        $restored = 0;

        foreach (new \RecursiveIteratorIterator($archive) as $entry) {
            /** @var \PharFileInfo $entry */
            if (!$entry->isFile()) {
                continue;
            }

            $full = str_replace('\\', '/', $entry->getPathname());
            $position = strpos($full, '/uploads/');
            if ($position === false) {
                continue;
            }

            $relative = substr($full, $position + 1);
            // Защита от ../ в именах файлов архива: такой архив не восстанавливаем.
            if (str_contains($relative, '..')) {
                throw new RuntimeException('недопустимый путь в архиве: ' . $relative);
            }

            $destination = $target . '/' . substr($relative, strlen('uploads/'));
            $dir = dirname($destination);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException('не удалось создать каталог ' . $dir);
            }

            if (!@copy($full, $destination)) {
                throw new RuntimeException('не удалось восстановить файл ' . $relative);
            }

            $restored++;
        }

        return $restored;
    }

    private static function envValue(string $key, string $default = ''): string
    {
        $value = getenv($key);

        return $value === false ? $default : (string) $value;
    }

    /**
     * Оставить в восстанавливаемом .env реквизиты текущей целевой БД:
     * дамп уже применён к ней, и сайт после перезапуска должен подключиться
     * к той же базе, а не к старой из архива.
     *
     * @param array<string, string> $values
     */
    public static function rewriteEnvDatabase(string $content, array $values): string
    {
        $parts = preg_split('/(\r\n|\n|\r)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $content;
        }

        $keys = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'];
        $seen = [];
        $result = [];
        $count = count($parts);
        for ($i = 0; $i < $count; $i += 2) {
            $line = $parts[$i];
            $eol = $parts[$i + 1] ?? '';
            if (preg_match('/^\s*(DB_HOST|DB_PORT|DB_NAME|DB_USER|DB_PASS)\s*=/', $line, $match) === 1
                && array_key_exists($match[1], $values)
            ) {
                $line = $match[1] . '=' . self::formatEnvValue((string) $values[$match[1]]);
                $seen[$match[1]] = true;
            }
            $result[] = $line;
            if ($i + 1 < $count) {
                $result[] = $eol;
            }
        }

        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $append = '';
        foreach ($keys as $key) {
            if (isset($values[$key]) && !isset($seen[$key])) {
                $append .= $key . '=' . self::formatEnvValue((string) $values[$key]) . $eol;
            }
        }
        $text = implode('', $result);
        if ($append !== '') {
            if ($text !== '' && !str_ends_with($text, "\n") && !str_ends_with($text, "\r")) {
                $append = $eol . $append;
            }
            $text .= $append;
        }

        return $text;
    }

    private static function formatEnvValue(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[A-Za-z0-9_.:\/+@=,-]+$/', $value) === 1) {
            return $value;
        }

        return '"' . addcslashes($value, "\\\"\r\n") . '"';
    }

    /**
     * Подготовить временные файлы конфигурации и отметки установки рядом с целевыми.
     *
     * `.env` планируется только при $withEnv, installed.lock — всегда, если он
     * есть в архиве (в старых архивах его может не быть). При $withEnv без
     * отметки в архиве восстановление отклоняется: иначе сайт с чужим .env
     * и базой без администратора мог бы остаться без установки.
     *
     * @return list<array{name:string,tmp:string,dest:string}>
     */
    private function stageConfigFiles(string $archivePath, bool $withEnv = false, bool $allowMissingLock = false): array
    {
        $prefix = 'phar://' . $archivePath . '/';
        $plan = [];

        try {
            if ($withEnv) {
                $envDest = $this->root . '/.env';
                if (is_file($prefix . '.env')) {
                    $tmp = $envDest . '.restore-' . bin2hex(random_bytes(6));
                    $mode = is_file($envDest) ? (fileperms($envDest) & 0777) : 0600;
                    $this->copyArchiveEntry($prefix . '.env', $tmp, $mode, '.env');
                    $envContent = @file_get_contents($tmp);
                    if ($envContent === false) {
                        throw new RuntimeException('не удалось прочитать восстановленный .env');
                    }
                    $targetEnv = [
                        'DB_HOST' => self::envValue('DB_HOST', 'localhost'),
                        'DB_PORT' => self::envValue('DB_PORT', '3306'),
                        'DB_NAME' => self::envValue('DB_NAME'),
                        'DB_USER' => self::envValue('DB_USER'),
                        'DB_PASS' => self::envValue('DB_PASS'),
                    ];
                    if (@file_put_contents($tmp, self::rewriteEnvDatabase($envContent, $targetEnv)) === false) {
                        throw new RuntimeException('не удалось обновить параметры БД в .env');
                    }
                    @chmod($tmp, $mode);
                    $plan[] = ['name' => '.env', 'tmp' => $tmp, 'dest' => $envDest];
                }
            }

            $lockName = null;
            if (is_file($prefix . 'installed.lock')) {
                $lockName = 'installed.lock';
            } elseif (is_file($prefix . 'storage/installed.lock')) {
                $lockName = 'storage/installed.lock';
            }

            if ($lockName === null) {
                if ($withEnv && !$allowMissingLock) {
                    throw new RuntimeException('в архиве нет installed.lock — отметка установки не восстановлена в storage');
                }
            } else {
                $lockDest = $this->root . '/storage/installed.lock';
                $dir = dirname($lockDest);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new RuntimeException('не удалось создать каталог ' . $dir);
                }
                $tmp = $dir . '/.restore-' . bin2hex(random_bytes(6)) . '.installed.lock';
                $this->copyArchiveEntry($prefix . $lockName, $tmp, 0444, 'installed.lock');
                $plan[] = ['name' => 'installed.lock', 'tmp' => $tmp, 'dest' => $lockDest];
            }
        } catch (Throwable $e) {
            $this->cleanupStagedConfig($plan);
            throw $e;
        }

        // Замена через rename идёт в пределах каталога: ему нужна запись.
        foreach ($plan as $item) {
            $dir = dirname($item['dest']);
            if (!is_dir($dir) || !is_writable($dir)) {
                $this->cleanupStagedConfig($plan);
                throw new RuntimeException('нет прав на запись в ' . $dir);
            }
        }

        return $plan;
    }

    private function copyArchiveEntry(string $source, string $destination, int $mode, string $name): void
    {
        if (!@copy($source, $destination)) {
            throw new RuntimeException('не удалось восстановить ' . $name);
        }
        @chmod($destination, $mode);
    }

    /** @param list<array{name:string,tmp:string,dest:string}> $plan */
    private function applyConfigPlan(array $plan): void
    {
        foreach ($plan as $item) {
            $tmp = $item['tmp'];
            $dest = $item['dest'];
            if (!is_file($tmp)) {
                throw new RuntimeException('не удалось восстановить ' . $item['name']);
            }

            // rename атомарно заменяет файл в том же каталоге, даже если
            // целевой файл доступен только для чтения (installed.lock 0444).
            if (@rename($tmp, $dest)) {
                continue;
            }

            // Windows не всегда переименовывает поверх существующего файла.
            if (is_file($dest)) {
                @chmod($dest, 0666);
                if (!@unlink($dest)) {
                    throw new RuntimeException('не удалось восстановить ' . $item['name']);
                }
            }
            if (!@rename($tmp, $dest)) {
                throw new RuntimeException('не удалось восстановить ' . $item['name']);
            }
        }
    }

    /** @param list<array{name:string,tmp:string,dest:string}> $plan */
    private function cleanupStagedConfig(array $plan): void
    {
        foreach ($plan as $item) {
            if (is_file($item['tmp'])) {
                @unlink($item['tmp']);
            }
        }
    }
}
