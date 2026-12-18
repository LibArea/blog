<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Request as RequestContract;
use App\Http\RequestField;
use Hleb\Reference\RequestInterface as HlebRequest;

/**
 * Адаптер Hleb2 → App\Contracts\Request.
 *
 * Оборачивает Hleb-запрос так, чтобы бизнес-логика читала POST-поля через
 * App\Http\RequestField (value/asString/asPositiveInt), не зная о Hleb.
 * Используется только в контроллерах (пограничный слой): там, где создаётся
 * сервис или валидатор, Hleb-request оборачивается этим адаптером.
 */
final class HlebRequestAdapter implements RequestContract
{
    public function __construct(private readonly HlebRequest $request)
    {
    }

    public function post(string $name): RequestField
    {
        return new RequestField($this->request->post($name)->value());
    }
}
