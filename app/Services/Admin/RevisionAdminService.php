<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Bootstrap\BaseContainer;
use App\Services\EditorJsRenderer;
use App\Services\I18n\TranslatorService;
use App\Services\RevisionDiff;
use App\Services\Security\Audit;

/**
 * Сценарии истории версий: поиск ревизии, рендер предпросмотра и diff,
 * транзакционный откат с созданием снимка текущего состояния.
 */
final class RevisionAdminService
{
    /**
     * Найти запись и принадлежащую ей ревизию.
     *
     * @return array{post: array<string, mixed>, revision: array<string, mixed>}|null
     */
    public function find(int $id, int $revisionId, ?string $type = null): ?array
    {
        $post = \App\Bootstrap\BaseContainer::instance()->entryAdminQuery()->findForEdit($id);
        if ($post === null || ($type !== null && (string) ($post['type'] ?? '') !== $type)) {
            return null;
        }

        $revision = \App\Bootstrap\BaseContainer::instance()->entryRevision()->find($revisionId);
        if ($revision === null || (int) $revision['entry_id'] !== $id) {
            return null;
        }

        return ['post' => $post, 'revision' => $revision];
    }

    /** @param array<string, mixed> $revision */
    public function previewHtml(array $revision): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $createdAt = (string) ($revision['created_at'] ?? '');
        $createdTs = $createdAt !== '' ? strtotime($createdAt) : false;
        $title = (string) ($revision['title'] ?? '');
        $excerpt = trim((string) ($revision['excerpt'] ?? ''));
        $content = (new EditorJsRenderer())->render((string) ($revision['content_json'] ?? ''));

        return '<div class="revision-preview">'
            . '<div class="text-secondary small mb-2">'
            . $e($this->t('admin.revision_view_meta', ['datetime' => $createdTs !== false ? date('d.m.Y H:i:s', $createdTs) : '—']))
            . '</div>'
            . '<h3 class="h5 mb-2">' . $e($title !== '' ? $title : $this->t('admin.revision_view_untitled')) . '</h3>'
            . ($excerpt !== '' ? '<p class="text-secondary">' . $e($excerpt) . '</p>' : '')
            . '<div class="m-content">' . $content . '</div>'
            . '</div>';
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $revision
     */
    public function diffHtml(array $post, array $revision): string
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

        return '<div class="revision-diff">' . $html . '</div>';
    }

    /**
     * Откатить запись к версии в транзакции с проверкой оптимистичной версии.
     *
     * @param array<string, mixed> $revision
     */
    public function restore(int $id, array $revision, int $userId, ?int $expectedVersion): bool
    {
        // Снимок текущего состояния и откат — в одной транзакции с проверкой версии:
        // устаревшая вкладка не должна отменить уже сделанное изменение.
        $restored = (bool) BaseContainer::instance()->database()->transaction(function () use ($id, $revision, $expectedVersion, $userId): bool {
            $current = \App\Bootstrap\BaseContainer::instance()->entryAdminQuery()->findForEdit($id);
            if ($current === null) {
                return false;
            }
            if ($expectedVersion !== null && (int) ($current['version'] ?? 1) !== $expectedVersion) {
                return false;
            }
            if ($expectedVersion !== null) {
                $locked = \App\Bootstrap\BaseContainer::instance()->entryAdminQuery()->lockVersion($id);
                if ($locked !== $expectedVersion) {
                    return false;
                }
            }

            \App\Bootstrap\BaseContainer::instance()->entryRevision()->snapshot($id, $current, $userId, 'restore');

            return \App\Bootstrap\BaseContainer::instance()->entry()->applyRevision($id, $revision, $expectedVersion);
        });

        if (!$restored) {
            return false;
        }

        Audit::log('post.restore_revision', 'post', $id, ['revision' => (int) ($revision['id'] ?? 0)]);

        return true;
    }

    /** @param array<string, mixed> $params */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }
}
