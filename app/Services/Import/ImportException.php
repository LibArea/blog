<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * Ошибка импорта, текст которой можно показать администратору.
 *
 * Сообщения безопасны: без путей, SQL и внутренних деталей. Остальные
 * исключения логируются, а пользователь получает общий текст.
 */
final class ImportException extends \RuntimeException
{
}
