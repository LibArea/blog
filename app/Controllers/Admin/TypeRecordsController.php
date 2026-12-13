<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\UserQuery;
use App\Services\Admin\TypeFields;
use App\Services\Auth\AuthService;
use App\Services\Content\PostTypes;
use App\Services\Content\EditorJsSanitizer;
use App\Services\Pagination\Paginator;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Универсальная админка для типов, объявленных плагином или конфигом.
 *
 * Список, форма и сохранение строятся по описанию типа: поля берутся из
 * PostTypes::fields(), значения — из post_meta через TypeFields.
 */
final class TypeRecordsController extends Controller
{
    use AdminHelpers;

    private const LIMIT = 50;

    public function index(string $type): string
    {
        $config = $this->type($type);
        $this->authorizeTypeAccess($type);

        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $offset = ($page - 1) * self::LIMIT;
        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));
        $status = (string) ($this->request()->get('status')?->asString() ?: 'all');
        $status = in_array($status, ['all', 'published', 'scheduled', 'draft', 'deleted'], true) ? $status : 'all';

        $managesAll = Gate::allowsCurrent(PostTypes::capability($type));
        $authorId = $managesAll ? null : (int) (new AuthService())->id();

        if ($status === 'deleted') {
            [$posts, $total] = PostAdminQuery::trashedPage(self::LIMIT, $offset, $authorId, $type);
        } else {
            [$posts, $total] = PostAdminQuery::adminPage($type, $query, $status, self::LIMIT, $offset, $authorId);
        }

        return $this->adminRender('admin/type/index', [
            'title' => $this->typeLabel($config),
            'active' => 'type-' . $type,
            'type' => $type,
            'typeConfig' => $config,
            'posts' => $posts,
            'query' => $query,
            'status' => $status,
            'counts' => PostAdminQuery::adminCounts($type, $authorId),
            'total' => $total,
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, self::LIMIT),
            'csrf' => Csrf::token(),
        ]);
    }

    public function create(string $type): string
    {
        $config = $this->type($type);
        $this->authorizeCreate($type);

        return $this->adminRender('admin/type/edit', [
            'title' => $this->typeLabel($config) . ' — ' . $this->t('post.new'),
            'active' => 'type-' . $type,
            'type' => $type,
            'typeConfig' => $config,
            'post' => null,
            'fieldDefs' => PostTypes::fields($type),
            'fieldValues' => [],
            'coAuthorUsers' => UserQuery::forAdminPage('', 500, 0)[0],
            'coAuthorIds' => [],
            'csrf' => Csrf::token(),
        ]);
    }

    public function store(string $type): void
    {
        $config = $this->type($type);
        $this->authorizeCreate($type);
        $data = $this->validate($type, null);

        $userId = (int) (new AuthService())->id();
        $id = Post::createPost($data + ['author_id' => $userId]);
        TypeFields::save($type, $id, $_POST);
        PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), $userId);

        $this->container->hooks()->doAction('post.saved', $id, $data, true);
        Session::setFlash('admin', $this->t('admin.type_created'));
        Redirect::to('/admin/type/' . $type . '/' . $id . '/edit');
    }

    public function edit(string $type, int $id): string
    {
        $config = $this->type($type);
        $post = $this->find($type, $id);
        $this->authorizePost($post);

        return $this->adminRender('admin/type/edit', [
            'title' => $this->typeLabel($config) . ' — ' . $this->t('post.edit'),
            'active' => 'type-' . $type,
            'type' => $type,
            'typeConfig' => $config,
            'post' => $post,
            'fieldDefs' => PostTypes::fields($type),
            'fieldValues' => TypeFields::values($type, $id),
            'coAuthorUsers' => UserQuery::forAdminPage('', 500, 0)[0],
            'coAuthorIds' => array_map(static fn (array $a): int => (int) $a['id'], PostAuthor::forPost($id)),
            'csrf' => Csrf::token(),
        ]);
    }

    public function update(string $type, int $id): void
    {
        $this->type($type);
        $post = $this->find($type, $id);
        $this->authorizePost($post);
        $data = $this->validate($type, $id);

        Post::updatePost($id, $data + [
            'cover_id' => $post['cover_id'] ?? null,
            'seo_title' => $post['seo_title'] ?? null,
            'seo_description' => $post['seo_description'] ?? null,
            'in_sitemap' => (int) ($post['in_sitemap'] ?? 0),
            'is_pinned' => (int) ($post['is_pinned'] ?? 0),
            'comments_closed' => (int) ($post['comments_closed'] ?? 0),
        ]);
        TypeFields::save($type, $id, $_POST);
        PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), (int) ($post['author_id'] ?? 0));

        $this->container->hooks()->doAction('post.saved', $id, $data, false);
        Session::setFlash('admin', $this->t('admin.type_saved'));
        Redirect::to('/admin/type/' . $type . '/' . $id . '/edit');
    }

    public function destroy(string $type, int $id): void
    {
        $this->checkCsrf('/admin/type/' . $type);
        $post = $this->find($type, $id);
        $this->authorizePost($post);
        Post::softDelete($id);
        Session::setFlash('admin', $this->t('admin.type_deleted'));
        Redirect::to('/admin/type/' . $type);
    }

    public function restore(string $type, int $id): void
    {
        $this->checkCsrf('/admin/type/' . $type . '?status=deleted');
        $row = PostAdminQuery::accessRow($id);
        if ($row === null || (string) $row['type'] !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
        $this->authorizePost($row);
        Post::restore($id);
        Session::setFlash('admin', $this->t('admin.post_restored'));
        Redirect::to('/admin/type/' . $type . '?status=deleted');
    }

    /** @return array<string, mixed> */
    private function validate(string $type, ?int $id): array
    {
        $back = $id === null
            ? '/admin/type/' . $type . '/create'
            : '/admin/type/' . $type . '/' . $id . '/edit';

        $this->checkCsrf($back);

        $title = trim((string) $this->request()->post('title')->asString());
        if ($title === '') {
            Session::setFlash('admin_error', $this->t('admin.title_required'));
            Redirect::to($back);
        }

        $slugInput = trim((string) $this->request()->post('slug')->asString());
        $status = trim((string) $this->request()->post('status')->asString());
        $status = in_array($status, ['draft', 'published'], true) ? $status : 'draft';

        $publishedAt = null;
        if ($status === 'published') {
            $input = trim((string) $this->request()->post('published_at')->asString());
            $timestamp = $input === '' ? time() : strtotime($input);
            $publishedAt = date('Y-m-d H:i:s', $timestamp === false ? time() : $timestamp);
        }

        $raw = $this->request()->post('content_json')->value();
        $contentJson = null;
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['blocks']) && is_array($decoded['blocks'])) {
                $contentJson = (new EditorJsSanitizer())->sanitize($raw);
            }
        }

        return [
            'type' => $type,
            'status' => $status,
            'title' => $title,
            'slug' => Post::uniqueSlug($slugInput !== '' ? $slugInput : $title, $id),
            'excerpt' => trim((string) $this->request()->post('excerpt')->asString()) ?: null,
            'content_json' => $contentJson,
            'published_at' => $publishedAt,
        ];
    }

    /** @return array<string, mixed> */
    private function find(string $type, int $id): array
    {
        $post = PostAdminQuery::findForEdit($id);
        if ($post === null || (string) ($post['type'] ?? '') !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $post;
    }

    /** @return array<string, mixed> */
    private function type(string $type): array
    {
        $config = PostTypes::get($type);
        if ($config === null || !isset(PostTypes::adminTypes()[$type])) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $config;
    }

    private function authorizeTypeAccess(string $type): void
    {
        if (!Gate::allowsCurrent(PostTypes::capability($type)) && !Gate::allowsCurrent('content.create')) {
            throw new \Hleb\Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /** @param array<string, mixed> $config */
    private function typeLabel(array $config): string
    {
        $label = (string) ($config['label'] ?? '');
        if ($label !== '' && preg_match('/^[a-z0-9._-]+$/i', $label)) {
            return $this->t($label);
        }

        return $label;
    }

    private function checkCsrf(string $back): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_expired'));
            Redirect::to($back);
            throw new \RuntimeException('Редирект не выполнен.');
        }
    }
}
