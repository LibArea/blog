<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Controllers\Admin\Concerns\TypeRecordHelpers;
use App\Services\Security\Audit;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Универсальная админка типов: действия с существующей записью — удаление,
 * восстановление и очередь модерации.
 */
final class TypeActionsController extends Controller
{
    use AdminHelpers;
    use TypeRecordHelpers;

    public function destroy(string $type, int $id): void
    {
        $post = $this->find($type, $id);
        $this->authorizePost($post);
        $this->container->entry()->softDelete($id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.type_deleted'));
        $this->container->appRedirect()->to(route('admin.type.index', ['type' => $type]));
    }

    public function restore(string $type, int $id): void
    {
        $row = $this->container->entryAdminQuery()->accessRow($id);
        if ($row === null || (string) $row['type'] !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
        $this->authorizePost($row);
        $this->container->entry()->restore($id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.post_restored'));
        $this->container->appRedirect()->to(route('admin.type.index', ['type' => $type]) . '?status=deleted');
    }

    /** Опубликовать запись из очереди модерации. */
    public function approve(string $type, int $id): void
    {
        $this->moderate($type, $id, 'published', 'admin.type_approved');
    }

    /** Отклонить запись из очереди модерации (вернуть в черновики). */
    public function reject(string $type, int $id): void
    {
        $this->moderate($type, $id, 'draft', 'admin.type_rejected');
    }

    private function moderate(string $type, int $id, string $status, string $messageKey): void
    {
        $back = route('admin.type.index', ['type' => $type]) . '?status=pending';
        $this->type($type);
        $post = $this->find($type, $id);
        $this->authorizeModeration($post);

        $expectedVersion = $this->request()->post('version')->asPositiveInt();
        $changed = $this->container->entry()->moderate($id, $status, $expectedVersion);

        if (!$changed) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.moderation_conflict'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $this->container->auditService()->log($status === 'published' ? 'post.approve' : 'post.reject', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t($messageKey));
        $this->container->appRedirect()->to($back);
    }
}
