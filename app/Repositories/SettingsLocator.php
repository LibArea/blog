<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Database;
use App\Models\Db;
use App\Services\Settings\SettingsSchema;
use App\Services\Settings\TypedSettings;

/**
 * Переходный локатор TypedSettings для legacy-сервисов со статическим API.
 *
 * Новый код получает TypedSettings через DI-контейнер. Кэш сбрасывается при
 * смене Database-адаптера (подмена в тестах) и по clearCache().
 */
final class SettingsLocator
{
    private static ?TypedSettings $service = null;

    private static ?Database $adapter = null;

    public static function get(): TypedSettings
    {
        $adapter = Db::adapter();
        if (self::$service === null || self::$adapter !== $adapter) {
            self::$service = new TypedSettings(
                new DbSettingsRepository($adapter),
                new SettingsSchema(),
            );
            self::$adapter = $adapter;
        }

        return self::$service;
    }

    public static function reset(): void
    {
        self::$service?->clearCache();
        self::$service = null;
        self::$adapter = null;
    }
}
