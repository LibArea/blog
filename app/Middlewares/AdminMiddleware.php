<?php

declare(strict_types=1);

namespace App\Middlewares;

use App\Services\Auth\AuthService;
use Hleb\Base\Middleware;
use Hleb\Http403ForbiddenException;
use Hleb\Static\Redirect;

/**
 * Доступ в админ-панель только для администраторов.
 *
 * Важно: HLEB2 выводит возвращаемое значение метода-middleware как контент.
 * Поэтому при успехе метод НЕ должен ничего возвращать (иначе в ответ
 * попадёт строка "1"). Прерывание доступа — redirect + return false.
 */
final class AdminMiddleware extends Middleware
{
    public function index()
    {
        $auth = new AuthService();

        if (!$auth->check()) {
            Redirect::to('/login');

            return false;
        }

        if (!$auth->isAdmin()) {
            throw new Http403ForbiddenException('Доступ запрещён');
        }

        return null;
    }
}