<?php

declare(strict_types=1);

namespace App\Services\Content;

/**
 * Запрошенный контент (запись для комментария и т. п.) не найден.
 *
 * Доменное исключение без привязки к HTTP-слою: контроллер сам решает,
 * превратить его в 404-ответ или обработать иначе.
 */
final class ContentNotFoundException extends \RuntimeException
{
}
