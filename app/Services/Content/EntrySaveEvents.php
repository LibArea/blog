<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\EntryAdminQuery;
use App\Services\Hooks\HookManager;
use App\Services\Hooks\Hooks;
use App\Services\Webmention\WebmentionOutgoingService;

/**
 * События после сохранения записи: хук `entry.saved` и постановка исходящих
 * webmention в очередь, если запись опубликована.
 *
 * Общий порядок для всех путей сохранения: админка постов, универсальная
 * админка типов и сервисы EntryCreator/EntryUpdater.
 */
final class EntrySaveEvents
{
    public function __construct(
        private readonly HookManager $hooks,
        private readonly EntryAdminQuery $entryAdminQuery,
        private readonly WebmentionOutgoingService $webmentionOutgoing,
    ) {
    }

    /**
     * @param array<string, mixed> $data подготовленные поля записи
     * @param bool $webmention ставить ли исходящие webmention; включается
     *                         только для постов с корневым адресом /{slug}
     */
    public function dispatch(int $id, array $data, bool $created, bool $webmention = false): void
    {
        $this->hooks->doAction(Hooks::ENTRY_SAVED, $id, $data, $created);

        if ($webmention && ($data['status'] ?? '') === 'published') {
            $row = $this->entryAdminQuery->findById($id);
            if ($row !== null) {
                $this->webmentionOutgoing->enqueueForPost($row);
            }
        }
    }
}
