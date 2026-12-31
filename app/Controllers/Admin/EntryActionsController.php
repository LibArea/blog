<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Export\EntryMarkdown;
use App\Services\Http\BinaryResponse;
use App\Services\Security\Audit;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Админка записей: массовые действия, удаление, восстановление и экспорт.
 */
final class EntryActionsController extends Controller
{
    use AdminHelpers;

    /** Массовые действия над постами: publish, draft, trash. */
    public function bulk(): void
    {
        $this->authorizeType('post');

        $action = trim((string) $this->request()->post('action')->asString());
        $raw = $this->request()->post('ids')->value();
        $ids = is_array($raw) ? array_slice(array_map('intval', $raw), 0, 200) : [];
        $ids = array_values(array_filter($ids, function (int $id): bool {
            $row = $this->container->entryAdminQuery()->accessRow($id);

            return $row !== null
                && $row['type'] === 'post'
                && $this->canManagePost($row);
        }));

        if ($ids === []) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.no_posts_selected'));
            $this->container->appRedirect()->to(route('admin.entries.index'));
        }

        $done = 0;

        if (in_array($action, ['publish', 'draft'], true)) {
            $done = $this->container->entry()->setStatusMany($ids, $action === 'publish' ? 'published' : 'draft');
            $this->container->auditService()->log('post.bulk_status', 'post', null, ['action' => $action, 'ids' => $ids]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.bulk_updated', ['count' => $done]));
        } elseif ($action === 'trash') {
            foreach ($ids as $id) {
                if ($this->container->entry()->softDelete($id)) {
                    $done++;
                    $this->container->hooks()->doAction(\App\Services\Hooks\Hooks::ENTRY_DELETED, $id);
                }
            }
            $this->container->auditService()->log('post.bulk_trash', 'post', null, ['ids' => $ids]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.bulk_trashed', ['count' => $done]));
        } else {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.unknown_action'));
        }

        $back = trim((string) $this->request()->post('back')->asString());

        $this->container->appRedirect()->to($back !== '' && str_starts_with($back, route('admin.dashboard')) ? $back : route('admin.entries.index'));
    }

    /** Мягкое удаление поста (POST). */
    public function destroy(int $id): void
    {
        $this->authorizeRecordOfType($id, 'post');

        if ($this->container->entry()->softDelete($id)) {
            $this->container->hooks()->doAction(\App\Services\Hooks\Hooks::ENTRY_DELETED, $id);
        }

        $this->container->auditService()->log('post.delete', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.post_moved_trash'));
        $this->container->appRedirect()->to(route('admin.dashboard'));
    }

    /** Восстановить мягко удалённый пост (POST). */
    public function restorePost(int $id): void
    {
        $this->authorizeRecordOfType($id, 'post');

        $this->container->entry()->restore($id);
        $this->container->auditService()->log('post.restore', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.post_restored'));
        $this->container->appRedirect()->to(route('admin.entries.index') . '?status=deleted');
    }

    /** Экспорт записи в Markdown (GET). */
    public function exportMarkdown(string $id): string
    {
        $this->authorizeRecord((int) $id);

        $post = $this->container->entryAdminQuery()->findById((int) $id);
        if ($post === null) {
            throw new Http404NotFoundException();
        }

        $document = (new EntryMarkdown())->render($post, $this->container->taxonomy()->forPostAllTypes((int) $post['id']));

        $slug = (string) $post['slug'] !== '' ? (string) $post['slug'] : 'post-' . $post['id'];

        BinaryResponse::send($document, 'text/markdown; charset=utf-8', [
            'Content-Disposition' => 'attachment; filename="' . $slug . '.md"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
