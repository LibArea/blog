<?php

declare(strict_types=1);

/**
 * Router для встроенного PHP-сервера в E2E-прогоне.
 *
 * Существующие файлы в public/ отдаём как есть (иначе CSS/JS уходят в
 * front controller и возвращаются с MIME text/html), остальные запросы
 * направляем в public/index.php.
 */

$public = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public';
$path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
$file = realpath($public . $path);
$publicPrefix = realpath($public) . DIRECTORY_SEPARATOR;

if (
    $file !== false
    && str_starts_with($file, $publicPrefix)
    && is_file($file)
) {
    return false;
}

require $public . DIRECTORY_SEPARATOR . 'index.php';
