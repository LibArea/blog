<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Concerns;

use App\Controllers\Concerns\Translates;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Services\Auth\AuthService;
use App\Services\Content\ContentAccess;
use App\Services\Content\PostTypes;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use Hleb\Http403ForbiddenException;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Общие помощники контроллеров админки: перевод, CSRF, JSON, рендер.
 */
trait AdminHelpers
{
    use Translates;

    /**
     * Право на управление типом записи.
     *
     * Раздел админки закрыт правом типа ещё в AdminMiddleware, но действие
     * с конкретной записью нужно проверять отдельно: иначе редактор с правом
     * на вопросы мог бы открыть `/admin/posts/{id}` с id вопроса.
     */
    protected function authorizeType(string $type): void
    {
        if (!Gate::allowsCurrent(PostTypes::capability($type))) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /** Можно ли создать запись типа: право типа или право на создание своего. */
    protected function canCreateType(string $type): bool
    {
        return Gate::allowsCurrent(PostTypes::capability($type)) || Gate::allowsCurrent('content.create');
    }

    /** Проверка права на создание записи типа. */
    protected function authorizeCreate(string $type): void
    {
        if (!$this->canCreateType($type)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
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
        $userId = (int) (new AuthService())->id();

        return ContentAccess::canManage(
            $post,
            $userId,
            Gate::allowsCurrent(PostTypes::capability((string) ($post['type'] ?? ''))),
            Gate::allowsCurrent('content.create'),
            PostAuthor::isCoAuthor((int) ($post['id'] ?? 0), $userId)
        );
    }

    /** @param array<string, mixed> $post */
    protected function authorizePost(array $post): void
    {
        if (!$this->canManagePost($post)) {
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

    /** Проверка CSRF для POST-действий админки: при провале — флеш и редирект. */
    protected function validCsrf(string $back): bool
    {
        if (Csrf::validate($this->request()->post('csrf')->asString())) {
            return true;
        }

        Session::setFlash('admin_error', $this->t('error.session_short'));
        Redirect::to($back);

        return false;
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
