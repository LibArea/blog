<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Controllers\Admin\Concerns\MediaAdminHelpers;
use App\Services\Auth\AuthService;
use App\Services\Content\MediaUploadService;
use App\Services\Hooks\Hooks;
use App\Services\Http\BinaryResponse;
use App\Services\Images\ImageProcessor;
use App\Services\Images\UploadException;
use App\Services\Pagination\Paginator;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use Hleb\Base\Controller;

/**
 * Админка: медиатека, окно выбора файла и загрузка изображений.
 * Удаление, alt, массовые операции и обложка — в MediaActionsController.
 */
final class MediaController extends Controller
{
    use AdminHelpers;
    use MediaAdminHelpers;

    /** Медиабиблиотека. */
    public function media(): string
    {
        $page = $this->pageNumber();
        $limit = 60;
        $offset = ($page - 1) * $limit;
        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));

        $total = $query !== '' ? $this->container->media()->countSearch($query) : $this->container->media()->count();

        return $this->adminRender('admin/media/index', [
            'title' => $this->t('admin.media_title'),
            'active' => 'media',
            'media' => $query !== '' ? $this->container->media()->search($query, $limit, $offset) : $this->container->media()->all($limit, $offset),
            'total' => $total,
            'query' => $query,
            'page' => $page,
            'hasMore' => $total > $page * $limit,
            'csrf' => Csrf::token(),
            'posts' => $this->container->entryAdminQuery()->titlesForSelect(
                100,
                $this->container->gate()->allowsCurrent('content.edit') ? null : (int) ($this->container->auth())->id()
            ),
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

        $ownerId = $this->container->gate()->allowsCurrent('media.manage')
            ? null
            : (int) ($this->container->auth())->id();

        if ($tab === 'recent') {
            $rows = $this->container->media()->all($limit, 0, $ownerId);
            $total = count($rows);
            $pages = 1;
        } else {
            $rows = $this->container->media()->search($query, $limit, ($page - 1) * $limit, $ownerId);
            $total = $this->container->media()->countSearch($query, $ownerId);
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
                'thumb' => ImageProcessor::variantPath($path, 480),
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
            'upload_url' => route('admin.media.upload', [], 'post'),
        ]);

        BinaryResponse::send($json, 'application/json; charset=utf-8', ['Cache-Control' => 'no-store']);
    }

    /** Загрузка изображения (JSON для EditorJS image-tool и библиотеки). */
    public function uploadMedia(): string
    {
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        $file = $this->request()->getFiles('file');
        if (!is_array($file)) {
            return $this->json(['success' => 0, 'message' => $this->t('admin.file_not_uploaded')]);
        }

        try {
            $image = $this->container->mediaUploadService()->upload($file, (int) ($this->container->auth())->id());
        } catch (UploadException $e) {
            return $this->json(['success' => 0, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->logFailure('media.upload', $e);

            return $this->json(['success' => 0, 'message' => $this->t('admin.upload_failed')]);
        }

        $id = $image['id'];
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
}
