<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Bootstrap\BaseContainer;
use App\Services\Hooks\Hooks;
use App\Services\Webmention\WebmentionOutgoingService;

/**
 * События после сохранения записи: хук `post.saved` и постановка исходящих
 * webmention в очередь, если запись опубликована.
 *
 * Общий порядок для всех путей сохранения: админка постов, универсальная
 * админка типов и сервисы EntryCreator/EntryUpdater.
 */
final class EntrySaveEvents
{
    /**
     * @param array<string, mixed> $data подготовленные поля записи
     * @param bool $webmention ставить ли исходящие webmention; включается
     *                         только для постов с корневым адресом /{slug}
     */
    public static function dispatch(int $id, array $data, bool $created, bool $webmention = false): void
    {
        BaseContainer::instance()->hooks()->doAction(Hooks::ENTRY_SAVED, $id, $data, $created);

        if ($webmention && ($data['status'] ?? '') === 'published') {
            $row = BaseContainer::instance()->entryAdminQuery()->findById($id);
            if ($row !== null) {
                (new WebmentionOutgoingService())->enqueueForPost($row);
            }
        }
    }
}
