<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Controllers\Admin\Concerns\MediaAdminHelpers;
use App\Models\Media;
use App\Models\PostAdminQuery;
use App\Services\Hooks\Hooks;
use App\Services\Images\ImageProcessor;
use App\Services\Security\Audit;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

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
        $item = $id > 0 ? Media::find($id) : null;

        if ($item !== null) {
            if (!$this->canManageMedia($item)) {
                Session::setFlash('admin_error', $this->t('admin.media_not_owner'));
                Redirect::to('/admin/media');

                return;
            }

            if (Media::usedAsAvatar($id) > 0) {
                Session::setFlash('admin_error', $this->t('admin.file_is_avatar'));
                Redirect::to('/admin/media');

                return;
            }

            if (Media::usedInPosts($id, (string) ($item['path'] ?? '')) > 0) {
                Session::setFlash('admin_error', $this->t('admin.file_in_use'));
                Redirect::to('/admin/media');

                return;
            }

            ImageProcessor::deleteFiles((string) ($item['path'] ?? ''));
            Media::delete($id);
            Audit::log('media.delete', 'media', $id);
            $this->container->hooks()->doAction(Hooks::MEDIA_DELETED, $id, (string) ($item['path'] ?? ''));
            Session::setFlash('admin', $this->t('admin.file_deleted'));
        }

        Redirect::to('/admin/media');
    }

    /** Обновить alt-текст медиафайла. */
    public function updateMediaAlt(): void
    {
        $id = $this->request()->post('id')->asPositiveInt();
        $alt = (string) $this->request()->post('alt')->asString();
        $item = $id > 0 ? Media::find($id) : null;

        if ($item === null) {
            Redirect::to('/admin/media');

            return;
        }

        if (!$this->canManageMedia($item)) {
            Session::setFlash('admin_error', $this->t('admin.media_not_owner'));
            Redirect::to('/admin/media');

            return;
        }

        if (Media::updateAlt($id, $alt)) {
            Audit::log('media.alt', 'media', $id);
            Session::setFlash('admin', $this->t('admin.media_alt_saved'));
        }

        Redirect::to('/admin/media');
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
            $item = Media::find($id);
            if ($item === null) {
                continue;
            }
            if (!$this->canManageMedia($item)) {
                $skipped++;
                continue;
            }
            if (Media::usedAsAvatar($id) > 0) {
                Session::setFlash('admin_error', $this->t('admin.file_is_avatar'));
                Redirect::to('/admin/media');
            }

            if (Media::usedInPosts($id, (string) ($item['path'] ?? '')) > 0) {
                $skipped++;
                continue;
            }
            ImageProcessor::deleteFiles((string) ($item['path'] ?? ''));
            Media::delete($id);
            $deleted++;
        }

        if ($deleted > 0) {
            Audit::log('media.bulk_delete', 'media', 0, ['deleted' => $deleted, 'skipped' => $skipped]);
            Session::setFlash('admin', $this->t('admin.media_bulk_deleted', ['count' => $deleted]));
        }

        if ($skipped > 0) {
            Session::setFlash('admin_error', $this->t('admin.media_bulk_skipped', ['count' => $skipped]));
        }

        Redirect::to('/admin/media');
    }

    /** Назначить медиафайл обложкой записи. */
    public function setMediaCover(): void
    {
        $mediaId = $this->request()->post('media_id')->asPositiveInt();
        $postId = $this->request()->post('post_id')->asPositiveInt();

        $media = $mediaId > 0 ? Media::find($mediaId) : null;
        $post = $postId > 0 ? PostAdminQuery::findById($postId) : null;

        if ($media === null || $post === null) {
            Session::setFlash('admin_error', $this->t('error.404.title'));
            Redirect::to('/admin/media');

            return;
        }

        if (!$this->canManageMedia($media)) {
            Session::setFlash('admin_error', $this->t('admin.media_not_owner'));
            Redirect::to('/admin/media');

            return;
        }

        PostAdminQuery::setCover($postId, $mediaId);
        Audit::log('media.cover', 'media', $mediaId, ['post' => $postId]);

        Session::setFlash('admin', $this->t('admin.media_cover_set', ['title' => (string) $post['title']]));
        Redirect::to('/admin/media');
    }
}
