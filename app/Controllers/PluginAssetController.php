<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Http\BinaryResponse;
use App\Services\Plugins\PluginAssets;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Выдача статики плагина: /plugin/{slug}/assets/{file}.
 *
 * Папка `plugins/` лежит вне DocumentRoot, поэтому напрямую браузеру
 * недоступна — иначе её пришлось бы показывать целиком. Здесь отдаются
 * только файлы из объявленной в манифесте папки `assets`, включая
 * вложенные подпапки, и только с известным расширением.
 */
final class PluginAssetController extends Controller
{
    /** Разрешённые типы файлов и их MIME. */
    private const MIME = [
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'gif' => 'image/gif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
    ];

    /**
     * Fallback для статики любой вложенности: /plugin/{slug}/assets/{path}.
     *
     * Остальные несовпавшие адреса уходят в стандартную 404.
     */
    public function fallback(): string
    {
        if (strtoupper($this->request()->getMethod()) !== 'GET') {
            throw new Http404NotFoundException();
        }

        $rawPath = $this->request()->getUri()->getPath() ?: '/';
        if (!str_starts_with($rawPath, '/plugin/')) {
            throw new Http404NotFoundException();
        }

        $rest = substr($rawPath, strlen('/plugin/'));
        $segments = explode('/', $rest);
        if (count($segments) < 3) {
            throw new Http404NotFoundException();
        }

        $slug = rawurldecode((string) array_shift($segments));
        if (array_shift($segments) !== 'assets') {
            throw new Http404NotFoundException();
        }

        $decoded = [];
        foreach ($segments as $segment) {
            $decoded[] = rawurldecode((string) $segment);
        }

        return $this->serve($slug, implode('/', $decoded));
    }

    /** Совместимый вход для старых вызовов (параметры маршрута). */
    public function asset(
        string $slug,
        string $file,
        string $d1 = '',
        string $d2 = '',
        string $d3 = '',
        string $d4 = '',
        string $d5 = ''
    ): string {
        $dirs = array_values(array_filter([$d1, $d2, $d3, $d4, $d5], static fn (string $part): bool => $part !== ''));

        return $this->serve($slug, implode('/', array_merge($dirs, [$file])));
    }

    private function serve(string $slug, string $relative): string
    {
        $manifest = $this->container->plugins()->manifest($slug);
        $folder = $manifest['assets'] ?? null;

        // Выключенный плагин не отдаёт свою статику.
        if ($manifest === null || $folder === null || !$this->container->plugins()->isActive($slug)) {
            throw new Http404NotFoundException();
        }

        if (PluginAssets::parsePath($relative) === null) {
            throw new Http404NotFoundException();
        }

        $path = PluginAssets::resolve((array) $manifest, $relative);
        if ($path === null) {
            throw new Http404NotFoundException();
        }

        $mime = self::MIME[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        if ($mime === null) {
            throw new Http404NotFoundException();
        }

        // Отдаём напрямую: в режиме отладки фреймворк дописывает панель в тело
        // GET-ответа, и JS/CSS плагина перестаёт разбираться браузером.
        $headers = ['Cache-Control' => 'public, max-age=31536000, immutable'];

        if ($mime === 'image/svg+xml') {
            // SVG — полноценный документ: при прямом открытии в нём может
            // выполниться скрипт в origin сайта. sandbox запрещает скрипты,
            // default-src 'none' — внешние загрузки; стили внутри SVG оставляем.
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; sandbox";
        }

        BinaryResponse::send((string) file_get_contents($path), $mime, $headers);
    }
}
