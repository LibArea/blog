<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\RuntimeConfig as RuntimeConfigContract;
use Hleb\Static\Settings as HlebSettings;

/**
 * Адаптер Hleb2 → App\Contracts\RuntimeConfig.
 *
 * Реализует интерфейс instance-методами, делегируя Hleb\Static\Settings.
 * Прикладной код ходит через фасад App\Models\RuntimeConfig (см.), который
 * держит этот адаптер.
 */
final class HlebConfigAdapter implements RuntimeConfigContract
{
    public function param(string $name, string $key): mixed
    {
        return HlebSettings::getParam($name, $key);
    }

    public function main(string $key): mixed
    {
        return HlebSettings::main($key);
    }
}
