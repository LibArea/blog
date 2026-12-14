<?php

declare(strict_types=1);

/*
 * Роутер для встроенного сервера PHP: отдаёт существующие файлы как есть,
 * всё остальное передаёт во фронт-контроллер. Нужен, чтобы работали адреса
 * с точкой в имени (/sitemap.xml, /robots.txt), которые php -S иначе не отдаёт.
 *
 * Запуск: php -S 127.0.0.1:8033 -t public bin/router.php
 */

$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$file = __DIR__ . '/../public' . $path;

if ($path !== '/' && is_file($file)) {
    return false;
}

require __DIR__ . '/../public/index.php';
