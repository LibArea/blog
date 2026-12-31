<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Admin\RevisionAdminService;
use App\Services\Auth\AuthService;
use App\Services\Http\BinaryResponse;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Админка: история версий — предпросмотр, сравнение, откат.
 */
final class RevisionController extends Controller
{
    use AdminHelpers;

    /** Предпросмотр версии: отрендеренный HTML без записи в пост. */
    public function revisionPreview(int $id, int $revisionId): string
    {
        $found = $this->resolveRevision($id, $revisionId);
        $this->authorizePost($found['post']);

        return $this->sendHtml($this->service()->previewHtml($found['revision']));
    }

    /** Предпросмотр версии записи произвольного типа (/admin/type/{type}/...). */
    public function typeRevisionPreview(string $type, int $id, int $revisionId): string
    {
        $found = $this->resolveRevision($id, $revisionId, $type);
        $this->authorizePost($found['post']);

        return $this->sendHtml($this->service()->previewHtml($found['revision']));
    }

    /** Сравнение версии с текущим состоянием поста (HTML для модалки). */
    public function revisionDiff(int $id, int $revisionId): string
    {
        $found = $this->resolveRevision($id, $revisionId);
        $this->authorizePost($found['post']);

        return $this->sendHtml($this->service()->diffHtml($found['post'], $found['revision']));
    }

    /** Сравнение версии записи произвольного типа (/admin/type/{type}/...). */
    public function typeRevisionDiff(string $type, int $id, int $revisionId): string
    {
        $found = $this->resolveRevision($id, $revisionId, $type);
        $this->authorizePost($found['post']);

        return $this->sendHtml($this->service()->diffHtml($found['post'], $found['revision']));
    }

    public function restoreRevision(int $id, int $revisionId): void
    {
        $this->restore($id, $revisionId, null, route('admin.entries.edit', ['id' => $id]));
    }

    /** Откат к версии записи произвольного типа (/admin/type/{type}/...). */
    public function typeRestoreRevision(string $type, int $id, int $revisionId): void
    {
        $this->restore($id, $revisionId, $type, route('admin.type.edit', ['type' => $type, 'id' => $id]));
    }

    private function restore(int $id, int $revisionId, ?string $type, string $back): void
    {
        $found = $this->service()->find($id, $revisionId, $type);
        if ($found === null) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.revision_not_found'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $this->authorizePost($found['post']);

        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;
        $userId = (int) ($this->container->auth())->id();

        if (!$this->service()->restore($id, $found['revision'], $userId, $expectedVersion)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.post_version_conflict'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $restoredTs = strtotime((string) ($found['revision']['created_at'] ?? ''));

        $this->container->appSession()->setFlash('admin', $this->t('admin.revision_restored', [
            'datetime' => date('d.m.Y H:i', $restoredTs === false ? time() : $restoredTs),
        ]));
        $this->container->appRedirect()->to($back);
    }

    /**
     * @return array{post: array<string, mixed>, revision: array<string, mixed>}
     */
    private function resolveRevision(int $id, int $revisionId, ?string $type = null): array
    {
        $found = $this->service()->find($id, $revisionId, $type);
        if ($found === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $found;
    }

    private function sendHtml(string $html): never
    {
        BinaryResponse::send($html, 'text/html; charset=utf-8', ['Cache-Control' => 'no-store']);
    }

    private function service(): RevisionAdminService
    {
        return $this->container->revisionAdminService();
    }
}
