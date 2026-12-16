<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Auth\AuthService;
use App\Services\Content\MediaUploadService;
use App\Services\Hooks\Hooks;
use App\Services\I18n\TranslatorService;
use App\Services\Images\UploadException;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\Throttle;
use Hleb\Base\Controller;
use Hleb\Static\Log;
use Hleb\Static\Response;

/**
 * Публичная загрузка изображений для редакторов плагинов (POST /media/upload).
 *
 * Доступна авторизованным пользователям с правом публикации или медиатеки;
 * результат тот же, что у /admin/media/upload, поэтому EditorJS image-tool
 * работает без доступа к админ-маршрутам.
 */
final class MediaController extends Controller
{
    public function upload(): string
    {
        Response::setHeader('Content-Type', 'application/json; charset=utf-8');

        $t = TranslatorService::instance();
        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $this->request()->post('csrf')->asString());
        if (!Csrf::validate($token)) {
            return $this->json(['success' => 0, 'message' => $t->t('error.session_short')], 403);
        }

        $userId = AuthService::currentId();
        if ($userId === null || !Gate::allowsCurrent('media.manage')) {
            return $this->json(['success' => 0, 'message' => $t->t('error.403.title')], 403);
        }

        if (!Throttle::attempt('media.upload:' . $userId, 30, 600)) {
            return $this->json(['success' => 0, 'message' => $t->t('error.too_many_requests')], 429);
        }

        $file = $_FILES['file'] ?? null;
        if (!is_array($file)) {
            return $this->json(['success' => 0, 'message' => $t->t('admin.file_not_uploaded')]);
        }

        try {
            $image = (new MediaUploadService())->upload($file, $userId);
        } catch (UploadException $e) {
            return $this->json(['success' => 0, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::error('media.upload: ' . $e->getMessage(), [
                'request_id' => $this->container->requestId()->get(),
                'place' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return $this->json(['success' => 0, 'message' => $t->t('admin.upload_failed')]);
        }

        $this->container->hooks()->doAction(Hooks::MEDIA_UPLOADED, $image['id'], $image);

        return $this->json([
            'success' => 1,
            'file' => [
                'url' => '/' . $image['path'],
                'size' => $image['bytes'],
                'name' => basename($image['path']),
                'id' => $image['id'],
            ],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): string
    {
        if ($status !== 200) {
            Response::setStatus($status);
        }

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"success":0}';
    }
}
