<?php

declare(strict_types=1);

namespace App\Middlewares;

use App\Services\Auth\AuthService;
use Hleb\Base\Middleware;
use Hleb\Http403ForbiddenException;
use Hleb\Static\Redirect;

/**
 * Доступ в админ-панель.
 *
 * Администратор видит все разделы. Модератор — только работу с комментариями:
 * остальные адреса ему не нужны, поэтому он перенаправляется на /admin/comments,
 * а прямой заход в чужие разделы даёт 403.
 *
 * Важно: HLEB2 выводит возвращаемое значение метода-middleware как контент.
 * Поэтому при успехе метод НЕ должен ничего возвращать (иначе в ответ
 * попадёт строка "1"). Прерывание доступа — redirect + return false.
 */
final class AdminMiddleware extends Middleware
{
    /** Разделы, доступные модератору. */
    private const MODERATOR_PATHS = ['/admin/comments'];

    public function index(): mixed
    {
        $auth = new AuthService();

        if (!$auth->check()) {
            Redirect::to('/login');

            return false;
        }

        if ($auth->isAdmin()) {
            return null;
        }

        if (!$auth->isModerator()) {
            throw new Http403ForbiddenException('Доступ запрещён');
        }

        $path = rtrim((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'), '/');

        foreach (self::MODERATOR_PATHS as $allowed) {
            if ($path === $allowed || str_starts_with($path, $allowed . '/')) {
                return null;
            }
        }

        Redirect::to('/admin/comments');

        return false;
    }
}
