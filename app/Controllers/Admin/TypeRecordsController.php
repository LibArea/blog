<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Db;
use App\Models\HlebRequestAdapter;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\PostAutosave;
use App\Models\PostRevision;
use App\Models\PostSlug;
use App\Models\Taxonomy;
use App\Services\Admin\PostFormService;
use App\Services\Admin\TypeFields;
use App\Services\Auth\AuthService;
use App\Services\Content\PostTypes;
use App\Services\Hooks\Hooks;
use App\Services\Pagination\Paginator;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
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
            new HlebRequestAdapter($this->request()),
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
        $sectionIds = $params['sectionIds'];

        if ($status === 'deleted') {
            [$posts, $total] = PostAdminQuery::trashedPage(self::LIMIT, $params['offset'], $authorId, $type, $sectionIds);
        } else {
            [$posts, $total] = PostAdminQuery::adminPage($type, $query, $status, self::LIMIT, $params['offset'], $authorId, $sectionIds);
        }

        return $this->adminRender('admin/type/index', [
            'title' => $this->typeLabel($config),
            'active' => 'type-' . $type,
            'type' => $type,
            'typeConfig' => $config,
            'posts' => $posts,
            'query' => $query,
            'status' => $status,
            'counts' => PostAdminQuery::adminCounts($type, $authorId, $sectionIds),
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
            'categories' => Taxonomy::all(Taxonomy::CATEGORY),
            'currentCategory' => null,
            'postTags' => [],
            'mediaList' => Media::all(200),
            'currentCover' => 0,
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

        $forms = $this->forms();
        $data = $forms->validateTypedData($type);
        $data = $this->applyModeration($type, $data);

        $userId = (int) (new AuthService())->id();
        $id = Db::transaction(function () use ($type, $data, $userId, $forms): int {
            $id = Post::createPost($data + ['author_id' => $userId]);
            $forms->syncTaxonomies($id, $data['category_id'], $data['tags']);
            TypeFields::save($type, $id, $_POST);
            PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), $userId);

            // Начальная версия записи сразу попадает в историю.
            $created = PostAdminQuery::findForEdit($id);
            if ($created !== null) {
                PostRevision::snapshot($id, $created, $userId, 'create');
            }

            return $id;
        });

        $this->container->hooks()->doAction(Hooks::POST_SAVED, $id, $data, true);
        Session::setFlash('admin', $this->t('admin.type_created'));
        $forms->flashSchedule($data);
        Redirect::to('/admin/type/' . $type . '/' . $id . '/edit');
    }

    public function edit(string $type, int $id): string
    {
        $config = $this->type($type);
        $post = $this->find($type, $id);
        $this->authorizePost($post);

        $allCategories = Taxonomy::all(Taxonomy::CATEGORY);
        $postTaxIds = $this->forms()->postTaxonomyIds($id);
        $currentCategory = null;
        foreach ($allCategories as $cat) {
            if (in_array((int) $cat['id'], $postTaxIds['categories'], true)) {
                $currentCategory = $cat['id'];
                break;
            }
        }

        return $this->adminRender('admin/type/edit', [
            'title' => $this->typeLabel($config) . ' — ' . $this->t('post.edit'),
            'active' => 'type-' . $type,
            'type' => $type,
            'typeConfig' => $config,
            'post' => $post,
            'fieldDefs' => PostTypes::fields($type),
            'fieldValues' => TypeFields::values($type, $id),
            'categories' => $allCategories,
            'currentCategory' => $currentCategory,
            'postTags' => $postTaxIds['tags'],
            'mediaList' => Media::all(200),
            'currentCover' => (int) ($post['cover_id'] ?? 0),
            'revisions' => PostRevision::forPost($id, 10),
            'autosave' => PostAutosave::get($id, (int) (new AuthService())->id()),
            ...$this->contentFormContext($id),
        ]);
    }

    public function update(string $type, int $id): void
    {
        $this->type($type);
        $post = $this->find($type, $id);
        $this->authorizePost($post);

        $forms = $this->forms();
        $data = $forms->validateTypedData($type, $id);
        $data = $this->applyModeration($type, $data);

        // Пустое или повреждённое тело из формы не должно затирать сохранённый контент.
        if ($data['content_json'] === null && (string) ($post['content_json'] ?? '') !== '') {
            $data['content_json'] = $post['content_json'];
        }

        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;
        $userId = (int) (new AuthService())->id();

        $updated = Db::transaction(function () use ($type, $id, $data, $post, $expectedVersion, $userId, $forms): bool {
            if (!Post::updatePost($id, $data + [
                'is_pinned' => (int) ($post['is_pinned'] ?? 0),
                'comments_closed' => (int) ($post['comments_closed'] ?? 0),
            ], $expectedVersion)) {
                return false;
            }
            PostSlug::remember($id, (string) ($post['slug'] ?? ''), $data['slug']);
            $forms->syncTaxonomies($id, $data['category_id'], $data['tags']);
            TypeFields::save($type, $id, $_POST);
            PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), (int) ($post['author_id'] ?? 0));

            // История версий — в той же транзакции, что и само сохранение.
            $saved = PostAdminQuery::findForEdit($id);
            if ($saved !== null) {
                PostRevision::snapshot($id, $saved, $userId, 'save');
            }

            return true;
        });

        if (!$updated) {
            // Присланный вариант сохраняем в автосохранении этого редактора,
            // чтобы его можно было сравнить с новой версией и восстановить.
            if (is_string($data['content_json'] ?? null) && $data['content_json'] !== '') {
                PostAutosave::save($id, [
                    'title' => $data['title'],
                    'excerpt' => $data['excerpt'],
                    'content_json' => $data['content_json'],
                ], $userId);
            }
            Session::setFlash('admin_error', $this->t('admin.post_version_conflict'));
            Redirect::to('/admin/type/' . $type . '/' . $id . '/edit');

            return;
        }

        // Очищаем только черновик этого редактора — чужие автосохранения не трогаем.
        PostAutosave::clear($id, $userId);

        $this->container->hooks()->doAction(Hooks::POST_SAVED, $id, $data, false);
        Session::setFlash('admin', $this->t('admin.type_saved'));
        $forms->flashSchedule($data);
        Redirect::to('/admin/type/' . $type . '/' . $id . '/edit');
    }

    /**
     * Автосохранение черновика из редактора (JSON).
     */
    public function autosave(string $type, int $id): string
    {
        $this->type($type);
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $this->request()->post('csrf')->asString());
        if (!Csrf::validate($token)) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.session_expired')]);
        }

        $row = PostAdminQuery::accessRow($id);
        if ($row === null || $row['type'] !== $type) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.404.title')]);
        }
        if (!$this->canManagePost($row)) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.403.title')]);
        }

        $forms = $this->forms();
        $contentJson = $forms->contentJson();

        // Черновик без тела не сохраняем: иначе он перекрывает осмысленную версию.
        if ($contentJson === null) {
            $errorKey = match ($forms->contentError()) {
                'too_big' => 'admin.content_too_big',
                'too_many_blocks' => 'admin.content_too_many_blocks',
                'invalid', 'no_blocks' => 'admin.content_invalid',
                default => 'admin.autosave_empty',
            };

            return (string) json_encode(['ok' => 0, 'message' => $this->t($errorKey)]);
        }

        PostAutosave::save($id, [
            'title' => (string) $this->request()->post('title')->asString(),
            'excerpt' => trim((string) $this->request()->post('excerpt')->asString()) ?: null,
            'content_json' => $contentJson,
        ], (int) (new AuthService())->id());

        return (string) json_encode(['ok' => 1, 'saved_at' => date('H:i:s')]);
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

    /** Опубликовать запись из очереди модерации. */
    public function approve(string $type, int $id): void
    {
        $this->moderate($type, $id, 'published', 'admin.type_approved');
    }

    /** Отклонить запись из очереди модерации (вернуть в черновики). */
    public function reject(string $type, int $id): void
    {
        $this->moderate($type, $id, 'draft', 'admin.type_rejected');
    }

    private function moderate(string $type, int $id, string $status, string $messageKey): void
    {
        $back = '/admin/type/' . $type . '?status=pending';
        $this->checkCsrf($back);
        $this->type($type);
        $post = $this->find($type, $id);
        $this->authorizeModeration($post);

        Post::setStatusMany([$id], $status);
        Audit::log($status === 'published' ? 'post.approve' : 'post.reject', 'post', $id);
        Session::setFlash('admin', $this->t($messageKey));
        Redirect::to($back);
    }

    /**
     * Учесть настройку модерации типа: если она включена, а у пользователя нет
     * права публиковать в выбранном разделе, запись уходит в очередь.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function applyModeration(string $type, array $data): array
    {
        if ($data['status'] !== 'published' || !PostTypes::moderation($type)) {
            return $data;
        }

        $categoryId = is_int($data['category_id'] ?? null) ? $data['category_id'] : null;
        if (!$this->canPublishType($type, $categoryId)) {
            $data['status'] = 'pending';
            $data['published_at'] = null;
        }

        return $data;
    }

    /** Может ли текущий пользователь публиковать записи типа без очереди. */
    private function canPublishType(string $type, ?int $categoryId): bool
    {
        $capability = PostTypes::capability($type);
        if (Gate::allowsCurrent($capability)) {
            return true;
        }

        return $categoryId !== null
            && $categoryId > 0
            && Gate::allowsCurrent($capability, ['type' => $type, 'category' => $categoryId]);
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
        $definition = PostTypes::definition($type);
        if ($definition === null || !isset(PostTypes::adminTypes()[$type])) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $definition->toArray();
    }

    private function authorizeTypeAccess(string $type): void
    {
        if (!Gate::allowsCurrent(PostTypes::capability($type))
            && !Gate::allowsCurrent('content.create')
            && SectionModerators::categoriesOf((int) (new AuthService())->id()) === []) {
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
