<?php

declare(strict_types=1);

namespace App\Services\Images;

/**
 * Ошибка загрузки, которую можно показать пользователю.
 *
 * Тексты таких исключений безопасны: без путей, SQL и внутренних деталей.
 * Всё остальное при загрузке логируется, а клиент получает общий текст.
 */
final class UploadException extends \RuntimeException
{
}
