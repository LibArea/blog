<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Controllers\Admin\Concerns\TypeRecordHelpers;
use App\Models\Taxonomy;
use App\Services\Auth\AuthService;
use App\Services\Content\EntrySaveEvents;
use App\Services\Pagination\Paginator;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;

/**
 * Универсальная админка для типов, объявленных плагином или конфигом:
 * список, форма, сохранение и автосохранение. Удаление, восстановление и
 * модерация — в TypeActionsController.
 */
final class TypeRecordsController extends Controller
{
    use AdminHelpers;
    use TypeRecordHelpers;

    private const LIMIT = 50;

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
            [$entries, $total] = $this->container->entryAdminQuery()->trashedPage(self::LIMIT, $params['offset'], $authorId, $type, $sectionIds);
        } else {
            [$entries, $total] = $this->container->entryAdminQuery()->adminPage($type, $query, $status, self::LIMIT, $params['offset'], $authorId, $sectionIds);
        }

        return $this->adminRender('admin/type/index', [
            'title' => $this->typeLabel($config),
            'active' => $this->adminActive($type),
            'type' => $type,
            'typeConfig' => $config,
            'posts' => $entries,
            'query' => $query,
            'status' => $status,
            'counts' => $this->container->entryAdminQuery()->adminCounts($type, $authorId, $sectionIds),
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
            'active' => $this->adminActive($type),
            'backUrl' => $this->adminBackUrl($type),
            'type' => $type,
            'typeConfig' => $config,
            'post' => null,
            'fieldDefs' => $this->container->entryTypes()->fields($type),
            'fieldValues' => [],
            'categories' => $this->container->taxonomy()->all(Taxonomy::CATEGORY, \App\Services\I18n\ContentI18n::defaultLocale()),
            'currentCategory' => null,
            'postTags' => [],
            'mediaList' => $this->mediaListForForm(),
            'currentCover' => 0,
            ...$this->contentFormContext(),
        ]);
    }

    public function store(string $type): void
    {
        $this->type($type);
        $this->authorizeCreate($type);

        if (!$this->allowCreateRate($type, route('admin.type.create', ['type' => $type]))) {
            return;
        }

        $forms = $this->forms();
        $data = $forms->validateTypedData($type);
        $data = $this->applyModeration($type, $data);
        $data['cover_id'] = $this->filterCoverId(isset($data['cover_id']) ? (int) $data['cover_id'] : null);

        $userId = (int) ($this->container->auth())->id();
        $postData = $this->request()->allPost(false);
        $typeFields = $this->container->typeFields();

        $id = ($this->container->entryAdminService($forms))->create($data, $userId, static function (int $id) use ($type, $postData, $typeFields): void {
            $typeFields->save($type, $id, $postData);
        });

        $this->container->entrySaveEvents()->dispatch($id, $data, true);
        $this->container->appSession()->setFlash('admin', $this->t('admin.type_created'));
        $forms->flashSchedule($data);
        $this->container->appRedirect()->to(route('admin.type.edit', ['type' => $type, 'id' => $id]));
    }

    public function edit(string $type, int $id): string
    {
        $config = $this->type($type);
        $entry = $this->find($type, $id);
        $this->authorizePost($entry);

        $allCategories = $this->container->taxonomy()->all(Taxonomy::CATEGORY, (string) ($entry['locale'] ?? ''));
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
            'active' => $this->adminActive($type),
            'backUrl' => $this->adminBackUrl($type),
            'type' => $type,
            'typeConfig' => $config,
            'post' => $entry,
            'fieldDefs' => $this->container->entryTypes()->fields($type),
            'fieldValues' => $this->container->typeFields()->values($type, $id),
            'categories' => $allCategories,
            'currentCategory' => $currentCategory,
            'postTags' => $postTaxIds['tags'],
            'mediaList' => $this->mediaListForForm(),
            'currentCover' => (int) ($entry['cover_id'] ?? 0),
            'revisions' => $this->container->entryRevision()->forPost($id, 10),
            'autosave' => $this->container->entryAutosave()->get($id, (int) ($this->container->auth())->id()),
            'preview_url' => $this->container->entry()->previewUrl($id),
            ...$this->contentFormContext($id),
        ]);
    }

    public function update(string $type, int $id): void
    {
        $this->type($type);
        $entry = $this->find($type, $id);
        $this->authorizePost($entry);

        $forms = $this->forms();
        $data = $forms->validateTypedData($type, $id);
        $data = $this->applyModeration($type, $data);
        $data['cover_id'] = $this->filterCoverId(isset($data['cover_id']) ? (int) $data['cover_id'] : null, $entry);

        // Если поле редактора вообще не передано, сохраняем прежнее тело.
        // Пустой ответ и явную очистку разбирает EntryFormService.
        if ($forms->contentState() === 'absent' && (string) ($entry['content_json'] ?? '') !== '') {
            $data['content_json'] = $entry['content_json'];
        }

        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;
        $userId = (int) ($this->container->auth())->id();
        $postData = $this->request()->allPost(false);
        $service = $this->container->entryAdminService($forms);
        $typeFields = $this->container->typeFields();

        $updated = $service->update(
            $id,
            $entry,
            $data + [
                'is_pinned' => (int) ($entry['is_pinned'] ?? 0),
                'comments_closed' => (int) ($entry['comments_closed'] ?? 0),
            ],
            $expectedVersion,
            $userId,
            static function (int $id) use ($type, $postData, $typeFields): void {
                $typeFields->save($type, $id, $postData);
            }
        );

        if (!$updated) {
            // Присланный вариант сохраняем в автосохранении этого редактора,
            // чтобы его можно было сравнить с новой версией и восстановить.
            $service->saveConflictAutosave($id, $data, $userId);
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.post_version_conflict'));
            $this->container->appRedirect()->to(route('admin.type.edit', ['type' => $type, 'id' => $id]));

            return;
        }

        // Очищаем только черновик этого редактора — чужие автосохранения не трогаем.
        $this->container->entryAutosave()->clear($id, $userId);

        $this->container->entrySaveEvents()->dispatch($id, $data, false);
        $savedMessage = $this->t('admin.type_saved');
        if ($forms->contentState() === 'clear') {
            $savedMessage .= ' ' . $this->t('admin.content_cleared');
        }
        $this->container->appSession()->setFlash('admin', $savedMessage);
        $forms->flashSchedule($data);
        $this->container->appRedirect()->to(route('admin.type.edit', ['type' => $type, 'id' => $id]));
    }

    /** Автосохранение черновика из редактора (JSON). */
    public function autosave(string $type, int $id): string
    {
        $this->type($type);
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        $row = $this->container->entryAdminQuery()->accessRow($id);
        if ($row === null || $row['type'] !== $type) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.404.title')]);
        }
        if (!$this->canManagePost($row)) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.403.title')]);
        }

        return (string) json_encode($this->forms()->autosave($id, (int) ($this->container->auth())->id()));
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
        if ($data['status'] !== 'published' || !$this->container->entryTypes()->moderation($type)) {
            return $data;
        }

        $categoryId = is_int($data['category_id'] ?? null) ? $data['category_id'] : null;
        if (!$this->container->contentPolicy()->canPublishType($type, $categoryId, (int) ($this->container->auth())->id())) {
            // Будущая дата остаётся в очереди: при одобрении запись выйдет
            // в назначенный час, а не в момент решения модератора.
            $data['status'] = 'pending';
        }

        return $data;
    }

    private function authorizeTypeAccess(string $type): void
    {
        if (!$this->container->contentPolicy()->canAccessTypeSection($type, (int) ($this->container->auth())->id())) {
            throw new \Hleb\Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /** Активный пункт меню для формы типа. */
    private function adminActive(string $type): string
    {
        return $type === 'question' ? 'questions' : 'type-' . $type;
    }

    /** Возврат из формы: у вопросов свой список. */
    private function adminBackUrl(string $type): string
    {
        return $type === 'question'
            ? route('admin.questions.index')
            : route('admin.type.index', ['type' => $type]);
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
}
