<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Http\BinaryResponse;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Статика темы: /theme-asset?s={slug}&f={path}.
 *
 * Нужна, чтобы тема оставалась самодостаточной папкой: её CSS, JS и картинки
 * лежат внутри `themes/{slug}/assets/`, а не размазаны по `public/assets/`.
 * Общие базовые стили (`layers.css`, `public-base.css`, `theme-base.css`)
 * подключаются из `public/assets/css` и документированы в `themes/README.md`.
 * Файлы отдаются только из объявленной папки и только известных типов.
 */
final class ThemeAssetController extends Controller
{
    private const MIME = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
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

    public function file(): string
    {
        $themes = $this->container->themes();
        $slug = trim((string) $this->request()->get('s')?->asString());
        $relative = ltrim((string) $this->request()->get('f')?->asString(), '/');

        if (!$themes->exists($slug) || $relative === '' || str_contains($relative, "\0")) {
            throw new Http404NotFoundException();
        }

        $base = realpath($themes->path($slug) . '/assets');
        $file = realpath($themes->path($slug) . '/assets/' . $relative);

        if ($base === false || $file === false || !is_file($file) || !str_starts_with($file, $base . DIRECTORY_SEPARATOR)) {
            throw new Http404NotFoundException();
        }

        $mime = self::MIME[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        if ($mime === null) {
            throw new Http404NotFoundException();
        }

        $headers = ['Cache-Control' => 'public, max-age=31536000, immutable'];

        if ($mime === 'image/svg+xml') {
            // SVG — полноценный документ: при прямом открытии в нём может
            // выполниться скрипт в origin сайта. sandbox запрещает скрипты,
            // default-src 'none' — внешние загрузки; стили внутри SVG оставляем.
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; sandbox";
        }

        BinaryResponse::send((string) file_get_contents($file), $mime, $headers);
    }
}
