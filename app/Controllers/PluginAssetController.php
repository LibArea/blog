<?php

declare(strict_types=1);

namespace App\Controllers;

use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Выдача статики плагина: /plugin/{slug}/assets/{file}.
 *
 * Папка `plugins/` лежит вне DocumentRoot, поэтому напрямую браузеру
 * недоступна — иначе её пришлось бы показывать целиком. Здесь отдаются
 * только файлы из объявленной в манифесте папки `assets`, только плоские
 * имена и только с известным расширением.
 */
final class PluginAssetController extends Controller
{
    /** Разрешённые типы файлов и их MIME. */
    private const MIME = [
        'js' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
    ];

    public function asset(string $slug, string $file): string
    {
        $manifest = $this->container->plugins()->manifest($slug);
        $folder = $manifest['assets'] ?? null;

        // Выключенный плагин не отдаёт свою статику.
        if ($manifest === null || $folder === null || !$this->container->plugins()->isActive($slug)) {
            throw new Http404NotFoundException();
        }

        $base = realpath((string) $manifest['dir'] . '/' . $folder);
        if ($base === false) {
            throw new Http404NotFoundException();
        }

        // Только имя файла: без подкаталогов, без «..» и служебных символов.
        if ($file !== basename($file) || !preg_match('/^[A-Za-z0-9._-]{1,120}$/', $file)) {
            throw new Http404NotFoundException();
        }

        $path = realpath($base . DIRECTORY_SEPARATOR . $file);
        if ($path === false || !is_file($path) || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            throw new Http404NotFoundException();
        }

        $mime = self::MIME[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        if ($mime === null) {
            throw new Http404NotFoundException();
        }

        $this->response()->setHeader('Content-Type', $mime);
        $this->response()->setHeader('Cache-Control', 'public, max-age=31536000, immutable');
        $this->response()->setHeader('X-Content-Type-Options', 'nosniff');

        return (string) file_get_contents($path);
    }
}
