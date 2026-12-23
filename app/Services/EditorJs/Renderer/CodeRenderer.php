<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;
use App\Services\I18n\TranslatorService;

final class CodeRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'code';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $code = (string) ($data['code'] ?? $data['text'] ?? '');
        $language = self::normalizeLanguage((string) ($data['language'] ?? ''));

        $translator = TranslatorService::instance();
        $copyLabel = $translator->t('content.code_copy');
        $copiedLabel = $translator->t('content.code_copied');

        $html = '<div class="code-block"><div class="code-block__head">';
        $html .= '<span class="code-block__lang">' . ($language !== '' ? InlineHtml::escape($language) : 'code') . '</span>';
        $html .= '<button type="button" class="code-block__copy" data-code-copy data-label="'
            . InlineHtml::escape($copyLabel) . '" data-copied-label="' . InlineHtml::escape($copiedLabel) . '">'
            . InlineHtml::escape($copyLabel) . '</button>';
        $html .= '</div><pre><code' . ($language !== '' ? ' class="language-' . $language . '"' : '') . '>'
            . InlineHtml::escape($code) . '</code></pre></div>';

        return $html;
    }

    /** Допустимое имя языка подсветки (совпадает с проверкой в TextRule). */
    public static function normalizeLanguage(string $raw): string
    {
        $language = strtolower(trim($raw));

        return preg_match('/^[a-z0-9_+#.-]{1,20}$/', $language) === 1 ? $language : '';
    }
}
