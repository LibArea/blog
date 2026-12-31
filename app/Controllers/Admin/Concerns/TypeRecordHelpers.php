<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Concerns;

use Hleb\Http404NotFoundException;

/**
 * Общие проверки записей произвольного типа для TypeRecordsController
 * и TypeActionsController.
 *
 * Требует AdminHelpers (перевод) в использующем контроллере.
 */
trait TypeRecordHelpers
{
    /** @return array<string, mixed> */
    private function find(string $type, int $id): array
    {
        $post = $this->container->entryAdminQuery()->findForEdit($id);
        if ($post === null || (string) ($post['type'] ?? '') !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $post;
    }

    /** @return array<string, mixed> */
    private function type(string $type): array
    {
        $definition = $this->container->entryTypes()->definition($type);
        if ($definition === null || !isset($this->container->entryTypes()->adminTypes()[$type])) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $definition->toArray();
    }
}
