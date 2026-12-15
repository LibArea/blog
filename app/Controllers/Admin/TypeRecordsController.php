<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Services\Hooks\Hooks;
use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Db;
use App\Models\Post;
use App\Models\PostSlug;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Services\Admin\PostFormService;
use App\Services\Admin\TypeFields;
use App\Services\Auth\AuthService;
use App\Services\Content\PostTypes;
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

    /** Разбор форм записи: общая валидация с типами постов и страниц. */
    private function forms(): PostFormService
    {
        return new PostFormService(
            $this->request(),
            fn (string $key, array $params = []): string => $this->t($key, $params)
        );
    }

    public function index(string $type): string
    {
        $config = $this->type($type);
        $this->authorizeTypeAccess($type);

        $params = $this->adminListParams($type, self::LIMIT);
        $query = $params['query'];
        $status = $params['status'];
        $authorId = $params['authorId'];

        if ($status === 'deleted') {
            [$posts, $total] = PostAdminQuery::trashedPage(self::LIMIT, $params['offset'], $authorId, $type);
        } else {
            [$posts, $total] = PostAdminQuery::adminPage($type, $query, $status, self::LIMIT, $params['offset'], $authorId);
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
            'page' => $params['page'],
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
            ...$this->contentFormContext(),
        ]);
    }

    public function store(string $type): void
    {
        $config = $this->type($type);
        $this->authorizeCreate($type);

        if (!$this->allowCreateRate($type, '/admin/type/' . $type . '/create')) {
            return;
        }

        $data = $this->forms()->validateTypedData($type);

        $userId = (int) (new AuthService())->id();
        $id = Db::transaction(function () use ($type, $data, $userId): int {
            $id = Post::createPost($data + ['author_id' => $userId]);
            TypeFields::save($type, $id, $_POST);
            PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), $userId);

            return $id;
        });

        $this->container->hooks()->doAction(Hooks::POST_SAVED, $id, $data, true);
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
            ...$this->contentFormContext($id),
        ]);
    }

    public function update(string $type, int $id): void
    {
        $this->type($type);
        $post = $this->find($type, $id);
        $this->authorizePost($post);
        $data = $this->forms()->validateTypedData($type, $id);

        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;

        $updated = Db::transaction(function () use ($type, $id, $data, $post, $expectedVersion): bool {
            if (!Post::updatePost($id, $data + [
                'cover_id' => $post['cover_id'] ?? null,
                'seo_title' => $post['seo_title'] ?? null,
                'seo_description' => $post['seo_description'] ?? null,
                'in_sitemap' => (int) ($post['in_sitemap'] ?? 0),
                'is_pinned' => (int) ($post['is_pinned'] ?? 0),
                'comments_closed' => (int) ($post['comments_closed'] ?? 0),
            ], $expectedVersion)) {
                return false;
            }
            PostSlug::remember($id, (string) ($post['slug'] ?? ''), (string) ($data['slug'] ?? ''));
            TypeFields::save($type, $id, $_POST);
            PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), (int) ($post['author_id'] ?? 0));

            return true;
        });

        if (!$updated) {
            Session::setFlash('admin_error', $this->t('admin.post_version_conflict'));
            Redirect::to('/admin/type/' . $type . '/' . $id . '/edit');

            return;
        }

        $this->container->hooks()->doAction(Hooks::POST_SAVED, $id, $data, false);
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
