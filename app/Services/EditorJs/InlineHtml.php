<?php

declare(strict_types=1);

namespace App\Services\EditorJs;

/**
 * Inline-разметка EditorJS → безопасный HTML.
 *
 * Разрешены только безопасные теги (жирный, курсив, код, ссылки и т.п.),
 * остальное превращается в текст. Используется рендерерами блоков.
 */
final class InlineHtml
{
    public const INLINE_TAGS = ['b', 'strong', 'i', 'em', 'u', 's', 'del', 'code', 'mark', 'sub', 'sup'];

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function rich(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (!str_contains($value, '<')) {
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $value = trim($value, " \t\n\r\0\x0B");
            $value = preg_replace('/^\x{00A0}+|\x{00A0}+$/u', '', $value) ?? '';

            return self::escape($value);
        }

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="editorjs-root">' . $value . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('editorjs-root');
        if (!$loaded || $root === null) {
            return self::escape($value);
        }

        return self::sanitizeNode($root);
    }

    /** Очистка URL: только http/https/mailto/относительные. */
    public static function cleanUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $decoded = htmlspecialchars_decode($url, ENT_QUOTES);

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $decoded) && !preg_match('#^(https?|mailto):#i', $decoded)) {
            return '';
        }

        if (!preg_match('#^(/|\.\.?/|https?://|mailto:)#i', $decoded)) {
            return '';
        }

        return $decoded;
    }

    private static function sanitizeNode(\DOMNode $node): string
    {
        $html = '';

        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $html .= self::escape((string) $child->nodeValue);
                continue;
            }

            if (!$child instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            if ($tag === 'br') {
                $html .= '<br>';
                continue;
            }

            if ($tag === 'a') {
                $href = self::cleanUrl((string) $child->getAttribute('href'));
                if ($href === '') {
                    $html .= self::sanitizeNode($child);
                    continue;
                }
                $html .= '<a href="' . self::escape($href) . '" target="_blank" rel="noopener noreferrer">'
                    . self::sanitizeNode($child) . '</a>';
                continue;
            }

            if (!in_array($tag, self::INLINE_TAGS, true)) {
                $html .= self::sanitizeNode($child);
                continue;
            }

            $html .= "<{$tag}>" . self::sanitizeNode($child) . "</{$tag}>";
        }

        return $html;
    }
}
