<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Db;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostRevision;
use App\Services\Auth\AuthService;
use App\Services\EditorJsRenderer;
use App\Services\Http\BinaryResponse;
use App\Services\RevisionDiff;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: история версий — предпросмотр, сравнение, откат.
 */
final class RevisionController extends Controller
{
    use AdminHelpers;

    /**
     * Предпросмотр версии: отрендеренный HTML без записи в пост.
     *
     * Отдаётся через BinaryResponse, иначе отладочная панель дописывается
     * в тело и фрагмент ломается.
     */
    public function revisionPreview(int $id, int $revisionId): string
    {
        $post = PostAdminQuery::findForEdit($id);
        $revision = PostRevision::find($revisionId);

        if ($post === null || $revision === null || (int) $revision['post_id'] !== $id) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);
        $this->sendPreview($revision);
    }

    /** Предпросмотр версии записи произвольного типа (/admin/type/{type}/...). */
    public function typeRevisionPreview(string $type, int $id, int $revisionId): string
    {
        $post = $this->typedPost($type, $id);
        $revision = PostRevision::find($revisionId);

        if ($revision === null || (int) $revision['post_id'] !== $id) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);
        $this->sendPreview($revision);
    }

    /**
     * Сравнение версии с текущим состоянием поста (HTML для модалки).
     */
    public function revisionDiff(int $id, int $revisionId): string
    {
        $post = PostAdminQuery::findForEdit($id);
        $revision = PostRevision::find($revisionId);

        if ($post === null || $revision === null || (int) $revision['post_id'] !== $id) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);
        $this->sendDiff($post, $revision);
    }

    /** Сравнение версии записи произвольного типа (/admin/type/{type}/...). */
    public function typeRevisionDiff(string $type, int $id, int $revisionId): string
    {
        $post = $this->typedPost($type, $id);
        $revision = PostRevision::find($revisionId);

        if ($revision === null || (int) $revision['post_id'] !== $id) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);
        $this->sendDiff($post, $revision);
    }

    public function restoreRevision(int $id, int $revisionId): void
    {
        $back = '/admin/posts/' . $id . '/edit';
        if (!$this->validCsrf($back)) {
            return;
        }

        $post = PostAdminQuery::findForEdit($id);
        $revision = PostRevision::find($revisionId);

        if ($post === null || $revision === null || (int) $revision['post_id'] !== $id) {
            Session::setFlash('admin_error', $this->t('admin.revision_not_found'));
            Redirect::to($back);

            return;
        }

        $this->authorizePost($post);
        $this->applyRestore($id, $revision, $back);
    }

    /** Откат к версии записи произвольного типа (/admin/type/{type}/...). */
    public function typeRestoreRevision(string $type, int $id, int $revisionId): void
    {
        $back = '/admin/type/' . $type . '/' . $id . '/edit';
        if (!$this->validCsrf($back)) {
            return;
        }

        $post = PostAdminQuery::findForEdit($id);
        $revision = PostRevision::find($revisionId);

        if ($post === null || (string) ($post['type'] ?? '') !== $type
            || $revision === null || (int) $revision['post_id'] !== $id) {
            Session::setFlash('admin_error', $this->t('admin.revision_not_found'));
            Redirect::to($back);

            return;
        }

        $this->authorizePost($post);
        $this->applyRestore($id, $revision, $back);
    }

    /** @return array<string, mixed> */
    private function typedPost(string $type, int $id): array
    {
        $post = PostAdminQuery::findForEdit($id);

        if ($post === null || (string) ($post['type'] ?? '') !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $post;
    }

    /** @param array<string, mixed> $revision */
    private function sendPreview(array $revision): never
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $createdAt = (string) ($revision['created_at'] ?? '');
        $createdTs = $createdAt !== '' ? strtotime($createdAt) : false;
        $title = (string) ($revision['title'] ?? '');
        $excerpt = trim((string) ($revision['excerpt'] ?? ''));
        $content = (new EditorJsRenderer())->render((string) ($revision['content_json'] ?? ''));

        $html = '<div class="revision-preview">'
            . '<div class="text-secondary small mb-2">'
            . $e($this->t('admin.revision_view_meta', ['datetime' => $createdTs !== false ? date('d.m.Y H:i:s', $createdTs) : '—']))
            . '</div>'
            . '<h3 class="h5 mb-2">' . $e($title !== '' ? $title : $this->t('admin.revision_view_untitled')) . '</h3>'
            . ($excerpt !== '' ? '<p class="text-secondary">' . $e($excerpt) . '</p>' : '')
            . '<div class="m-content">' . $content . '</div>'
            . '</div>';

        BinaryResponse::send($html, 'text/html; charset=utf-8', ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $revision
     */
    private function sendDiff(array $post, array $revision): never
    {
        $rows = (new RevisionDiff())->compare($revision, $post);

        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $labels = [
            'added' => $this->t('admin.diff_added'),
            'removed' => $this->t('admin.diff_removed'),
            'changed' => $this->t('admin.diff_changed'),
        ];
        $badges = [
            'added' => 'success',
            'removed' => 'danger',
            'changed' => 'warning',
        ];

        if ($rows === []) {
            $html = '<div class="alert alert-secondary mb-0">' . $e($this->t('admin.diff_empty')) . '</div>';
        } else {
            $html = '<div class="list-group list-group-flush">';
            foreach ($rows as $row) {
                $type = (string) $row['type'];
                $html .= '<div class="list-group-item px-0">'
                    . '<div class="d-flex justify-content-between align-items-center mb-1">'
                    . '<strong class="small">' . $e((string) $row['label']) . '</strong>'
                    . '<span class="badge text-bg-' . ($badges[$type] ?? 'secondary') . '">' . $e($labels[$type] ?? $type) . '</span>'
                    . '</div>';

                if ((string) $row['from'] !== '') {
                    $html .= '<div class="small text-danger text-break">− ' . $e((string) $row['from']) . '</div>';
                }
                if ((string) $row['to'] !== '') {
                    $html .= '<div class="small text-success text-break">+ ' . $e((string) $row['to']) . '</div>';
                }

                $html .= '</div>';
            }
            $html .= '</div>';
        }

        BinaryResponse::send(
            '<div class="revision-diff">' . $html . '</div>',
            'text/html; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    /** @param array<string, mixed> $revision */
    private function applyRestore(int $id, array $revision, string $back): void
    {
        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;
        $userId = (int) (new AuthService())->id();

        // Снимок текущего состояния и откат — в одной транзакции с проверкой версии:
        // устаревшая вкладка не должна отменять уже сделанное изменение.
        $restored = Db::transaction(function () use ($id, $revision, $expectedVersion, $userId): bool {
            $current = PostAdminQuery::findForEdit($id);
            if ($current === null) {
                return false;
            }
            if ($expectedVersion !== null && (int) ($current['version'] ?? 1) !== $expectedVersion) {
                return false;
            }
            if ($expectedVersion !== null) {
                $locked = PostAdminQuery::lockVersion($id);
                if ($locked !== $expectedVersion) {
                    return false;
                }
            }

            PostRevision::snapshot($id, $current, $userId, 'restore');

            return Post::applyRevision($id, $revision, $expectedVersion);
        });

        if (!$restored) {
            Session::setFlash('admin_error', $this->t('admin.post_version_conflict'));
            Redirect::to($back);

            return;
        }

        Audit::log('post.restore_revision', 'post', $id, ['revision' => (int) ($revision['id'] ?? 0)]);

        $restoredTs = strtotime((string) ($revision['created_at'] ?? ''));

        Session::setFlash('admin', $this->t('admin.revision_restored', [
            'datetime' => date('d.m.Y H:i', $restoredTs === false ? time() : $restoredTs),
        ]));
        Redirect::to($back);
    }
}
