<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

use App\Services\I18n\TranslatorService;

/**
 * Перевод строк интерфейса в контроллерах.
 *
 * Раньше этот трёхстрочный метод был скопирован в семь контроллеров
 * и в трейт админки; теперь копия одна.
 */
trait Translates
{
    /**
     * Перевод строки интерфейса.
     *
     * @param array<string, scalar> $params
     */
    protected function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }
}
