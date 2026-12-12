<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Concerns;

use App\Controllers\Concerns\Translates;
use App\Models\PostAdminQuery;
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

    /** Право на управление записью по её id, включая записи в корзине. */
    protected function authorizeRecord(int $id): void
    {
        $type = PostAdminQuery::typeOf($id);
        if ($type === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizeType($type);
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
