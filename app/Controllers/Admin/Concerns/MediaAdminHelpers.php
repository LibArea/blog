<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Concerns;

use App\Services\Auth\AuthService;
use Hleb\Static\Log;

/**
 * Общие проверки и логирование админ-контроллеров медиатеки.
 *
 * Требует AdminHelpers в использующем контроллере (перевод, рендер, JSON).
 */
trait MediaAdminHelpers
{
    /**
     * Можно ли менять и удалять файл: администратору — любой, остальным —
     * только загруженный им самим (старые файлы без владельца доступны админу).
     *
     * @param array<string, mixed> $item
     */
    private function canManageMedia(array $item): bool
    {
        $auth = $this->container->auth();
        $userId = (int) $auth->id();

        return $auth->isAdmin() || ($userId > 0 && (int) ($item['user_id'] ?? 0) === $userId);
    }

    /** Внутренняя ошибка загрузки: детали в лог, клиенту — общий текст. */
    private function logFailure(string $context, \Throwable $e): void
    {
        Log::error($context . ': ' . $e->getMessage(), [
            'request_id' => $this->container->requestId()->get(),
            'place' => $e->getFile() . ':' . $e->getLine(),
        ]);
    }
}
