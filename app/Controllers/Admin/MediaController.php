<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Media;
use App\Models\PostAdminQuery;
use App\Services\Auth\AuthService;
use App\Services\Pagination\Paginator;
use App\Services\Http\BinaryResponse;
use App\Services\Hooks\Hooks;
use App\Services\Images\ImageProcessor;
use App\Services\Images\UploadException;
use App\Services\Security\Audit;
use App\Models\Db;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Log;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: медиатека, загрузка файлов, выбор обложки.
 */
final class MediaController extends Controller
{
    use AdminHelpers;

    /**
     * Медиабиблиотека.
     */
    public function media(): string
    {
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $limit = 60;
        $offset = ($page - 1) * $limit;
        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));

        $total = $query !== '' ? Media::countSearch($query) : Media::count();

        return $this->adminRender('admin/media/index', [
            'title' => $this->t('admin.media_title'),
            'active' => 'media',
            'media' => $query !== '' ? Media::search($query, $limit, $offset) : Media::all($limit, $offset),
            'total' => $total,
            'query' => $query,
            'page' => $page,
            'hasMore' => $total > $page * $limit,
            'csrf' => Csrf::token(),
            'posts' => PostAdminQuery::titlesForSelect(100),
        ]);
    }


    /**
     * Страница медиатеки для выбора обложки: JSON с миниатюрами.
     *
     * Ответ отдаётся через BinaryResponse: в режиме отладки фреймворк
     * дописывает панель в тело GET-ответа и JSON перестаёт разбираться.
     */
    public function mediaPicker(): string
    {
        $tab = (string) ($this->request()->get('tab')?->asString() ?: 'recent');
        $tab = in_array($tab, ['recent', 'all'], true) ? $tab : 'recent';

        $query = $tab === 'all' ? trim((string) $this->request()->get('q')?->asString()) : '';
        $requestedPage = (int) $this->request()->get('page')?->asPositiveInt();
        $page = $tab === 'all' && $requestedPage > 0 ? $requestedPage : 1;
        $limit = $tab === 'recent' ? 12 : 24;

        if ($tab === 'recent') {
            $rows = Media::all($limit);
            $total = count($rows);
            $pages = 1;
        } else {
            $rows = Media::search($query, $limit, ($page - 1) * $limit);
            $total = Media::countSearch($query);
            $pages = Paginator::lastPageFor($total, $limit);
        }

        $items = [];

        foreach ($rows as $media) {
            $path = (string) ($media['path'] ?? '');
            if ($path === '') {
                continue;
            }

            $items[] = [
                'id' => (int) $media['id'],
                'path' => $path,
                'name' => basename($path),
                'alt' => (string) ($media['alt'] ?? ''),
                'thumb' => \App\Services\Images\ImageProcessor::variantPath($path, 480),
                'url' => '/' . ltrim($path, '/'),
                'width' => (int) ($media['width'] ?? 0),
                'height' => (int) ($media['height'] ?? 0),
            ];
        }

        $json = $this->json([
            'items' => $items,
            'tab' => $tab,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'csrf' => Csrf::token(),
            'upload_url' => '/admin/media/upload',
        ]);

        BinaryResponse::send($json, 'application/json; charset=utf-8', ['Cache-Control' => 'no-store']);
    }


    /**
     * Можно ли менять и удалять файл: администратору — любой, остальным —
     * только загруженный им самим (старые файлы без владельца доступны админу).
     *
     * @param array<string, mixed> $item
     */
    private function canManageMedia(array $item): bool
    {
        $auth = new AuthService();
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

    /**
     * Загрузка изображения (JSON для EditorJS image-tool и библиотеки).
     */
    public function uploadMedia(): string
    {
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        // CSRF: заголовок от кастомного загрузчика либо поле формы.
        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $this->request()->post('csrf')->asString());
        if (!Csrf::validate($token)) {
            return $this->json(['success' => 0, 'message' => $this->t('error.session_short')]);
        }

        $file = $_FILES['file'] ?? null;
        if (!is_array($file)) {
            return $this->json(['success' => 0, 'message' => $this->t('admin.file_not_uploaded')]);
        }

        try {
            $image = (new ImageProcessor())->storeUpload($file);
        } catch (UploadException $e) {
            return $this->json(['success' => 0, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->logFailure('media.upload', $e);

            return $this->json(['success' => 0, 'message' => $this->t('admin.upload_failed')]);
        }

        $id = Media::create([
            'disk' => 'local',
            'purpose' => 'post',
            'user_id' => (new AuthService())->id(),
            'path' => $image['path'],
            'mime' => $image['mime'],
            'width' => $image['width'],
            'height' => $image['height'],
            'bytes' => $image['bytes'],
        ]);

        $this->container->hooks()->doAction(Hooks::MEDIA_UPLOADED, $id, $image);

        return $this->json([
            'success' => 1,
            'file' => [
                'url' => '/' . $image['path'],
                'size' => $image['bytes'],
                'name' => basename($image['path']),
                'id' => $id,
            ],
        ]);
    }


    /** Удалить медиафайл и запись. */
    public function deleteMedia(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/media');
            return;
        }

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

            \App\Services\Images\ImageProcessor::deleteFiles((string) ($item['path'] ?? ''));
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
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/media');
            return;
        }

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
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/media');
            return;
        }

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
            \App\Services\Images\ImageProcessor::deleteFiles((string) ($item['path'] ?? ''));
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
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/media');
            return;
        }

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

        Db::run(
            "UPDATE `posts` SET `cover_id` = ?, `updated_at` = NOW(), `version` = `version` + 1 WHERE `id` = ?",
            [$mediaId, $postId]
        );
        Audit::log('media.cover', 'media', $mediaId, ['post' => $postId]);

        Session::setFlash('admin', $this->t('admin.media_cover_set', ['title' => (string) $post['title']]));
        Redirect::to('/admin/media');
    }
}
