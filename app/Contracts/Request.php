<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Http\RequestField;

/**
 * HTTP-запрос без привязки к фреймворку.
 *
 * Бизнес-логика (сервисы, валидаторы) читает поля через post()/get(), не зная,
 * что запрос пришёл из Hleb. Доменный DTO (App\Http\Request) и адаптер
 * (App\Models\HlebRequestAdapter) реализуют интерфейс.
 */
interface Request
{
    /** POST-поле с безопасным приведением типа. */
    public function post(string $name): RequestField;
}
