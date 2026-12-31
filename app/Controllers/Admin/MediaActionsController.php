<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Controllers\Admin\Concerns\MediaAdminHelpers;
use App\Services\Hooks\Hooks;
use App\Services\Images\ImageProcessor;
use App\Services\Security\Audit;
use Hleb\Base\Controller;

/**
 * Админка: действия с файлами медиатеки — удаление, alt, массовое удаление,
 * назначение обложкой.
 */
final class MediaActionsController extends Controller
{
    use AdminHelpers;
    use MediaAdminHelpers;

    /** Удалить медиафайл и запись. */
    public function deleteMedia(): void
    {
        $id = $this->request()->post('id')->asPositiveInt();
        $item = $id > 0 ? $this->container->media()->find($id) : null;

        if ($item !== null) {
            if (!$this->canManageMedia($item)) {
                $this->container->appSession()->setFlash('admin_error', $this->t('admin.media_not_owner'));
                $this->container->appRedirect()->to(route('admin.media.index'));

                return;
            }

            if ($this->container->media()->usedAsAvatar($id) > 0) {
                $this->container->appSession()->setFlash('admin_error', $this->t('admin.file_is_avatar'));
                $this->container->appRedirect()->to(route('admin.media.index'));

                return;
            }

            if ($this->container->media()->usedInEntries($id, (string) ($item['path'] ?? '')) > 0) {
                $this->container->appSession()->setFlash('admin_error', $this->t('admin.file_in_use'));
                $this->container->appRedirect()->to(route('admin.media.index'));

                return;
            }

            ImageProcessor::deleteFiles((string) ($item['path'] ?? ''));
            $this->container->media()->delete($id);
            $this->container->auditService()->log('media.delete', 'media', $id);
            $this->container->hooks()->doAction(Hooks::MEDIA_DELETED, $id, (string) ($item['path'] ?? ''));
            $this->container->appSession()->setFlash('admin', $this->t('admin.file_deleted'));
        }

        $this->container->appRedirect()->to(route('admin.media.index'));
    }

    /** Обновить alt-текст медиафайла. */
    public function updateMediaAlt(): void
    {
        $id = $this->request()->post('id')->asPositiveInt();
        $alt = (string) $this->request()->post('alt')->asString();
        $item = $id > 0 ? $this->container->media()->find($id) : null;

        if ($item === null) {
            $this->container->appRedirect()->to(route('admin.media.index'));

            return;
        }

        if (!$this->canManageMedia($item)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.media_not_owner'));
            $this->container->appRedirect()->to(route('admin.media.index'));

            return;
        }

        if ($this->container->media()->updateAlt($id, $alt)) {
            $this->container->auditService()->log('media.alt', 'media', $id);
            $this->container->appSession()->setFlash('admin', $this->t('admin.media_alt_saved'));
        }

        $this->container->appRedirect()->to(route('admin.media.index'));
    }

    /** Удалить несколько медиафайлов сразу (используемые пропускаются). */
    public function bulkDeleteMedia(): void
    {
        $raw = $this->request()->post('ids')->value();
        $ids = is_array($raw) ? array_values(array_unique(array_map('intval', $raw))) : [];
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));

        $deleted = 0;
        $skipped = 0;

        foreach (array_slice($ids, 0, 200) as $id) {
            $item = $this->container->media()->find($id);
            if ($item === null) {
                continue;
            }
            if (!$this->canManageMedia($item)) {
                $skipped++;
                continue;
            }
            if ($this->container->media()->usedAsAvatar($id) > 0) {
                $this->container->appSession()->setFlash('admin_error', $this->t('admin.file_is_avatar'));
                $this->container->appRedirect()->to(route('admin.media.index'));
            }

            if ($this->container->media()->usedInEntries($id, (string) ($item['path'] ?? '')) > 0) {
                $skipped++;
                continue;
            }
            ImageProcessor::deleteFiles((string) ($item['path'] ?? ''));
            $this->container->media()->delete($id);
            $deleted++;
        }

        if ($deleted > 0) {
            $this->container->auditService()->log('media.bulk_delete', 'media', 0, ['deleted' => $deleted, 'skipped' => $skipped]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.media_bulk_deleted', ['count' => $deleted]));
        }

        if ($skipped > 0) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.media_bulk_skipped', ['count' => $skipped]));
        }

        $this->container->appRedirect()->to(route('admin.media.index'));
    }

    /** Назначить медиафайл обложкой записи. */
    public function setMediaCover(): void
    {
        $mediaId = $this->request()->post('media_id')->asPositiveInt();
        $postId = $this->request()->post('entry_id')->asPositiveInt();

        $media = $mediaId > 0 ? $this->container->media()->find($mediaId) : null;
        $post = $postId > 0 ? $this->container->entryAdminQuery()->findById($postId) : null;

        if ($media === null || $post === null) {
            $this->container->appSession()->setFlash('admin_error', $this->t('error.404.title'));
            $this->container->appRedirect()->to(route('admin.media.index'));

            return;
        }

        if (!$this->canManageMedia($media)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.media_not_owner'));
            $this->container->appRedirect()->to(route('admin.media.index'));

            return;
        }

        if (!$this->canManagePost($post)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('error.403.title'));
            $this->container->appRedirect()->to(route('admin.media.index'));

            return;
        }

        $this->container->entryAdminQuery()->setCover($postId, $mediaId);
        $this->container->auditService()->log('media.cover', 'media', $mediaId, ['post' => $postId]);

        $this->container->appSession()->setFlash('admin', $this->t('admin.media_cover_set', ['title' => (string) $post['title']]));
        $this->container->appRedirect()->to(route('admin.media.index'));
    }
}
