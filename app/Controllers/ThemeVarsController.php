<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Themes\ThemeVars;
use Hleb\Base\Controller;
use Hleb\Static\Response;

/**
 * CSS с переменными активной темы (`/theme.css`).
 *
 * Вынесен из шаблонов, чтобы строгая CSP не требовала 'unsafe-inline'
 * для стилей. Ответ кэшируется по ETag и меняется вместе с настройками.
 */
final class ThemeVarsController extends Controller
{
    public function css(): string
    {
        $css = ThemeVars::css();
        $etag = '"' . sha1($css) . '"';

        Response::setHeader('Content-Type', 'text/css; charset=utf-8');
        Response::setHeader('Cache-Control', 'public, max-age=3600');
        Response::setHeader('ETag', $etag);

        if (trim($this->request()->getHeaderLine('If-None-Match')) === $etag) {
            Response::setStatus(304);

            return '';
        }

        return $css;
    }
}
