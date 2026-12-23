<?php

declare(strict_types=1);

namespace App\Contracts;

use PDO;

/**
 * Раннер миграций без привязки к фреймворку.
 *
 * Сервисы (установщик, мигратор плагинов) зависят только от контракта и не знают,
 * каким пакетом выполняются миграции. Реализация по умолчанию — HlebMigrationAdapter
 * (обёртка над phphleb/migration).
 */
interface MigrationRunner
{
    /**
     * Применить неприменённые миграции из каталога.
     *
     * @param string $directory каталог с файлами Migration_<версия>_<имя>.php
     * @param string $table таблица учёта применённых версий
     * @return list<string> имена классов применённых миграций
     */
    public function run(PDO $pdo, string $directory, string $table = 'migrations'): array;
}
