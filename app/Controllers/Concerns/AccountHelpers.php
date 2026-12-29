<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

use App\Services\Auth\AuthService;

/**
 * Общие помощники кабинета: сервис входа, обязательный пользователь и возврат с ошибкой.
 */
trait AccountHelpers
{
    /**
     * Для неавторизованных страниц.
     */
    private function service(): AuthService
    {
        return $this->container->auth();
    }

    /**
     * Текущий пользователь или редирект на вход.
     *
     * @return array<string, mixed>
     */
    private function requireUser(): array
    {
        $user = $this->service()->user();

        if ($user === null) {
            $this->container->appRedirect()->to(route('login'));

            // Redirect завершает запрос; исключение нужно только для анализа типов.
            throw new \RuntimeException('Требуется авторизация.');
        }

        return $user;
    }

    /**
     * Редирект назад с флеш-ошибкой.
     */
    private function backWithError(string $key, string $message, string $to = '/'): never
    {
        $this->container->appSession()->setFlash($key, $message);

        // Шаблоны форм читают только общий флеш `form`: без дубля сообщение
        // об ошибке поля (ник, адрес, пароль) не показывалось вовсе.
        if ($key !== 'form') {
            $this->container->appSession()->setFlash('form', $message);
        }

        $this->container->appRedirect()->to($to);

        // Redirect завершает запрос; исключение нужно для анализа типов.
        throw new \RuntimeException('Редирект не выполнен.');
    }
}
