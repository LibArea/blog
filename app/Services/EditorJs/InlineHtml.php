<?php

declare(strict_types=1);

namespace App\Services\EditorJs;

/**
 * Inline-разметка EditorJS → безопасный HTML.
 *
 * Единственный санитайзер inline-разметки: используется рендерерами блоков
 * (rich) и анонсами ленты через App\Services\Content\InlineHtml (sanitize
 * с белым списком EXCERPT_TAGS). Разрешены только безопасные теги,
 * остальное превращается в текст.
 */
final class InlineHtml
{
    public const INLINE_TAGS = ['b', 'strong', 'i', 'em', 'u', 's', 'del', 'code', 'mark', 'sub', 'sup'];

    /** Теги анонса в лентах: без ссылок, mark, del, sub и sup. */
    public const EXCERPT_TAGS = ['b', 'strong', 'i', 'em', 'u', 's', 'code', 'br'];

    /** Полный набор тегов rich-разметки: INLINE_TAGS, перенос строки и ссылки. */
    private const RICH_TAGS = ['b', 'strong', 'i', 'em', 'u', 's', 'del', 'code', 'mark', 'sub', 'sup', 'br', 'a'];

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function rich(string $value): string
    {
        return self::sanitize($value, self::RICH_TAGS);
    }

    /**
     * Очистить inline-разметку с заданным белым списком тегов.
     *
     * Неизвестные санитайзеру теги из списка игнорируются: даже если передать
     * 'script', он не попадёт в результат.
     *
     * @param list<string> $allowedTags
     */
    public static function sanitize(string $value, array $allowedTags = self::RICH_TAGS): string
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

        $tags = array_values(array_intersect($allowedTags, self::RICH_TAGS));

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

        return self::sanitizeNode($root, $tags);
    }

    /** Очистка URL: только http/https/mailto/относительные. */
    public static function cleanUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $decoded = htmlspecialchars_decode($url, ENT_QUOTES);

        // Протокол-относительные адреса (//host/path) и их обходы с обратным
        // слэшем (/\host) или управляющими символами браузер нормализует в
        // //host — это ссылка на чужой домен. Разрешены только пути от одного /.
        if (preg_match('#^/[/\\\\]#', $decoded) === 1 || preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1) {
            return '';
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $decoded) && !preg_match('#^(https?|mailto):#i', $decoded)) {
            return '';
        }

        if (!preg_match('#^(/|\.\.?/|https?://|mailto:)#i', $decoded)) {
            return '';
        }

        return $decoded;
    }

    /** @param list<string> $tags */
    private static function sanitizeNode(\DOMNode $node, array $tags): string
    {
        $html = '';

        foreach ($node->childNodes as $child) {
            // Внутри <script>/<style> libxml хранит текст как CDATA-секцию.
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $html .= self::escape((string) $child->nodeValue);
                continue;
            }

            if (!$child instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            if ($tag === 'br') {
                if (in_array('br', $tags, true)) {
                    $html .= '<br>';
                }
                continue;
            }

            if ($tag === 'a' && in_array('a', $tags, true)) {
                $href = self::cleanUrl((string) $child->getAttribute('href'));
                if ($href === '') {
                    $html .= self::sanitizeNode($child, $tags);
                    continue;
                }
                $html .= '<a href="' . self::escape($href) . '" target="_blank" rel="noopener noreferrer">'
                    . self::sanitizeNode($child, $tags) . '</a>';
                continue;
            }

            if (!in_array($tag, $tags, true)) {
                $html .= self::sanitizeNode($child, $tags);
                continue;
            }

            $html .= "<{$tag}>" . self::sanitizeNode($child, $tags) . "</{$tag}>";
        }

        return $html;
    }
}
