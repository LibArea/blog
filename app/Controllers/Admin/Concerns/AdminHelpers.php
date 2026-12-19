<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Concerns;

use App\Controllers\Concerns\Translates;
use App\Models\HlebRequestAdapter;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\UserQuery;
use App\Services\Admin\PostFormService;
use App\Services\Auth\AuthService;
use App\Services\Content\PostTypes;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\Throttle;
use Hleb\Http403ForbiddenException;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Общие помощники контроллеров админки: перевод, JSON, рендер.
 */
trait AdminHelpers
{
    use Translates;

    /**
     * Разбор форм записи: валидация, таксономии, контент.
     *
     * Единая фабрика для контроллеров постов, страниц и типов записей.
     */
    protected function forms(): PostFormService
    {
        return new PostFormService(
            new HlebRequestAdapter($this->request()),
            fn (string $key, array $params = []): string => $this->t($key, $params)
        );
    }

    /**
     * Право на управление типом записи.
     *
     * Раздел админки закрыт правом типа ещё в AdminMiddleware, но действие
     * с конкретной записью нужно проверять отдельно: иначе редактор с правом
     * на вопросы мог бы открыть `/admin/posts/{id}` с id вопроса.
     */
    protected function authorizeType(string $type): void
    {
        if (!ContentPolicy::canManageType($type, (int) (new AuthService())->id())) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /** Можно ли создать запись типа: право типа или право на создание своего. */
    protected function canCreateType(string $type): bool
    {
        return ContentPolicy::canCreateType($type, (int) (new AuthService())->id());
    }

    /** Проверка права на создание записи типа. */
    protected function authorizeCreate(string $type): void
    {
        if (!$this->canCreateType($type)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /**
     * Ограничение частоты создания записей: не больше 20 за 10 минут на пользователя.
     * При превышении — флеш и редирект на форму создания.
     */
    protected function allowCreateRate(string $type, string $back): bool
    {
        $userId = (int) (new AuthService())->id();

        if ($userId < 1 || Throttle::attempt('content.create.' . $type . ':' . $userId, 20, 600)) {
            return true;
        }

        Session::setFlash('admin_error', $this->t('admin.create_rate_limited'));
        Redirect::to($back);

        return false;
    }

    /**
     * Можно ли управлять конкретной записью.
     *
     * Чужая запись требует права типа (редактор, админ). Свою можно
     * править с `content.create` — так работает автор без права на чужие.
     *
     * @param array<string, mixed> $post
     */
    protected function canManagePost(array $post): bool
    {
        return ContentPolicy::canManagePost($post, (int) (new AuthService())->id());
    }

    /** @param array<string, mixed> $post */
    protected function authorizePost(array $post): void
    {
        if (!$this->canManagePost($post)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /**
     * Доступ к модерации записи (одобрение/отклонение очереди): право типа
     * или модератор раздела. Право content.create на свои записи не даёт
     * одобрять собственную очередь.
     *
     * @param array<string, mixed> $post
     */
    protected function authorizeModeration(array $post): void
    {
        if (!ContentPolicy::canModeratePost($post, (int) (new AuthService())->id())) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /** Право на управление записью по её id, включая записи в корзине. */
    protected function authorizeRecord(int $id): void
    {
        $row = PostAdminQuery::accessRow($id);
        if ($row === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (!$this->canManagePost($row)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /**
     * Право на управление записью по id с проверкой ожидаемого типа.
     *
     * Раздел админки закрыт правом своего типа, но id в запросе может
     * принадлежать другому типу: такая запись считается не найденной.
     *
     * @return array{id:int,type:string,author_id:int}
     */
    protected function authorizeRecordOfType(int $id, string $type): array
    {
        $row = PostAdminQuery::accessRow($id);
        if ($row === null || $row['type'] !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (!$this->canManagePost($row)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }

        return $row;
    }

    /**
     * Разбор параметров списка записей в админке.
     *
     * Единая логика для постов и записей произвольных типов: страница, поиск,
     * статус, ограничение по автору — если роль не управляет всеми записями типа.
     * Модератору раздела дополнительно отдаются id его категорий: список тогда
     * показывает и записи из его разделов, и свои.
     *
     * @return array{page:int, offset:int, query:string, status:string, authorId:?int, sectionIds:list<int>, managesAll:bool}
     */
    protected function adminListParams(string $type, int $limit): array
    {
        $page = max(1, (int) ($this->request()->get('page')?->asPositiveInt() ?? 1));
        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));
        $status = (string) ($this->request()->get('status')?->asString() ?: 'all');

        if (!in_array($status, ['all', 'published', 'scheduled', 'draft', 'pending', 'deleted'], true)) {
            $status = 'all';
        }

        $userId = (int) (new AuthService())->id();
        $managesAll = ContentPolicy::canManageType($type, $userId);

        return [
            'page' => $page,
            'offset' => ($page - 1) * $limit,
            'query' => $query,
            'status' => $status,
            'authorId' => $managesAll ? null : $userId,
            'sectionIds' => $managesAll ? [] : ContentPolicy::moderatedCategoryIds($userId),
            'managesAll' => $managesAll,
        ];
    }


    /**
     * Общий контекст формы записи: CSRF-токен и соавторы.
     *
     * @param int|null $id id редактируемой записи; null — форма создания
     * @return array{csrf:string, coAuthorUsers:array<int, array<string, mixed>>, coAuthorIds:list<int>}
     */
    protected function contentFormContext(?int $id = null): array
    {
        $coAuthorIds = $id === null
            ? []
            : array_map(static fn (array $a): int => (int) $a['id'], PostAuthor::forPost($id));

        return [
            'csrf' => Csrf::token(),
            'coAuthorUsers' => UserQuery::forCoauthorPicker($coAuthorIds),
            'coAuthorIds' => $coAuthorIds,
        ];
    }


    /**
     * JSON-ответ.
     *
     * @param array<string, mixed> $data
     */
    protected function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"success":0}';
    }


    /**
     * Рендер внутри layout админки с проверкой прав администратора.
     *
     * @param array<string, mixed> $params
     */
    protected function adminRender(string $template, array $params = []): string
    {
        return $this->container->viewFinder()->render($template, $params);
    }

}
