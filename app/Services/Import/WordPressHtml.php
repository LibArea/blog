<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Content\EditorJsSanitizer;

/**
 * Преобразование HTML из WordPress в блоки Editor.js.
 *
 * Понимает заголовки, абзацы, списки (включая вложенные), цитаты, код,
 * таблицы, изображения и разделители. Неизвестные блоки разбираются
 * по вложенным элементам, вставки iframe/script отбрасываются.
 */
final class WordPressHtml
{
    public function __construct(private readonly EditorJsSanitizer $sanitizer)
    {
    }

    /** @return array<int, array<string, mixed>> */
    public function blocks(string $html): array
    {
        $html = trim($html);
        if ($html === '') {
            return [];
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML(
            '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">'
            . '<div id="wxr-root">' . $html . '</div>',
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$ok) {
            return [];
        }

        $root = $doc->getElementById('wxr-root');
        if ($root === null) {
            return [];
        }

        $blocks = [];
        $buffer = [];

        foreach ($root->childNodes as $node) {
            self::walk($node, $doc, $blocks, $buffer);
        }
        self::flush($blocks, $buffer);

        return $blocks;
    }

    public function toEditorJson(string $html): ?string
    {
        $blocks = $this->blocks($html);
        if ($blocks === []) {
            return null;
        }

        $json = json_encode(
            ['time' => time(), 'blocks' => $blocks, 'version' => 'wxr'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if (!is_string($json)) {
            return null;
        }

        return $this->sanitizer->sanitize($json);
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<int, string> $buffer
     */
    private static function walk(\DOMNode $node, \DOMDocument $doc, array &$blocks, array &$buffer): void
    {
        if ($node instanceof \DOMText) {
            $text = $node->nodeValue ?? '';
            if (trim($text) !== '') {
                $buffer[] = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            return;
        }

        if (!$node instanceof \DOMElement) {
            return;
        }

        $tag = strtolower($node->nodeName);

        switch ($tag) {
            case 'script':
            case 'style':
            case 'iframe':
            case 'video':
            case 'audio':
            case 'embed':
            case 'object':
            case 'form':
            case 'noscript':
                return;

            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                self::flush($blocks, $buffer);
                $level = max(2, min(6, (int) substr($tag, 1)));
                $text = trim(self::inner($node));
                if ($text !== '') {
                    $blocks[] = ['type' => 'header', 'data' => ['text' => $text, 'level' => $level]];
                }
                return;

            case 'p':
                self::flush($blocks, $buffer);
                $text = trim(self::inner($node));
                if ($text !== '' && strip_tags($text) !== '') {
                    $blocks[] = ['type' => 'paragraph', 'data' => ['text' => $text]];
                }
                return;

            case 'ul':
            case 'ol':
                self::flush($blocks, $buffer);
                $items = self::items($node);
                if ($items !== []) {
                    $blocks[] = [
                        'type' => 'list',
                        'data' => [
                            'style' => $tag === 'ol' ? 'ordered' : 'unordered',
                            'items' => $items,
                        ],
                    ];
                }
                return;

            case 'blockquote':
                self::flush($blocks, $buffer);
                $caption = '';
                foreach ($node->childNodes as $child) {
                    if ($child instanceof \DOMElement && in_array(strtolower($child->nodeName), ['cite', 'footer'], true)) {
                        $caption = trim($child->textContent);
                    }
                }
                $text = trim(self::inner($node));
                if ($text !== '') {
                    $blocks[] = ['type' => 'quote', 'data' => ['text' => $text, 'caption' => $caption]];
                }
                return;

            case 'pre':
                self::flush($blocks, $buffer);
                $code = trim($node->textContent);
                if ($code !== '') {
                    $blocks[] = ['type' => 'code', 'data' => ['code' => $code]];
                }
                return;

            case 'hr':
                self::flush($blocks, $buffer);
                $blocks[] = ['type' => 'delimiter', 'data' => []];
                return;

            case 'table':
                self::flush($blocks, $buffer);
                $rows = [];
                $withHeadings = false;
                foreach ($node->getElementsByTagName('tr') as $tr) {
                    $cells = [];
                    foreach ($tr->childNodes as $cell) {
                        if (!$cell instanceof \DOMElement) {
                            continue;
                        }
                        $cellTag = strtolower($cell->nodeName);
                        if ($cellTag !== 'td' && $cellTag !== 'th') {
                            continue;
                        }
                        if ($cellTag === 'th') {
                            $withHeadings = true;
                        }
                        $cells[] = trim(self::inner($cell));
                    }
                    if ($cells !== []) {
                        $rows[] = $cells;
                    }
                }
                if ($rows !== []) {
                    $blocks[] = [
                        'type' => 'table',
                        'data' => ['content' => $rows, 'withHeadings' => $withHeadings],
                    ];
                }
                return;

            case 'img':
                self::flush($blocks, $buffer);
                $src = trim($node->getAttribute('src'));
                if ($src !== '') {
                    $blocks[] = [
                        'type' => 'image',
                        'data' => [
                            'file' => ['url' => $src],
                            'caption' => trim($node->getAttribute('alt')),
                        ],
                    ];
                }
                return;

            case 'figure':
                self::flush($blocks, $buffer);
                $img = null;
                $caption = '';
                foreach ($node->childNodes as $child) {
                    if (!$child instanceof \DOMElement) {
                        continue;
                    }
                    $childTag = strtolower($child->nodeName);
                    if ($childTag === 'img' && $img === null) {
                        $img = $child;
                    } elseif ($childTag === 'figcaption') {
                        $caption = trim($child->textContent);
                    }
                }
                if ($img instanceof \DOMElement && trim($img->getAttribute('src')) !== '') {
                    $blocks[] = [
                        'type' => 'image',
                        'data' => [
                            'file' => ['url' => trim($img->getAttribute('src'))],
                            'caption' => $caption !== '' ? $caption : trim($img->getAttribute('alt')),
                        ],
                    ];
                }
                return;

            case 'br':
                $buffer[] = '<br>';
                return;

            case 'div':
            case 'section':
            case 'article':
            case 'main':
            case 'header':
            case 'footer':
            case 'aside':
                self::flush($blocks, $buffer);
                foreach ($node->childNodes as $child) {
                    self::walk($child, $doc, $blocks, $buffer);
                }
                self::flush($blocks, $buffer);
                return;
        }

        if (self::isInline($tag)) {
            $buffer[] = self::inner($node);
            return;
        }

        // Неизвестный блочный элемент: разбираем вложенность.
        foreach ($node->childNodes as $child) {
            self::walk($child, $doc, $blocks, $buffer);
        }
        self::flush($blocks, $buffer);
    }

    private static function isInline(string $tag): bool
    {
        return in_array($tag, [
            'a', 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'code', 'span',
            'small', 'sup', 'sub', 'mark', 'abbr', 'time', 'kbd', 'samp', 'var',
        ], true);
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<int, string> $buffer
     */
    private static function flush(array &$blocks, array &$buffer): void
    {
        if ($buffer === []) {
            return;
        }

        $text = trim(implode('', $buffer));
        $buffer = [];

        if ($text === '' || strip_tags($text) === '') {
            return;
        }

        $blocks[] = ['type' => 'paragraph', 'data' => ['text' => $text]];
    }

    /**
     * @return array<int, mixed>
     */
    private static function items(\DOMElement $list): array
    {
        $items = [];
        foreach ($list->childNodes as $li) {
            if (!$li instanceof \DOMElement || strtolower($li->nodeName) !== 'li') {
                continue;
            }

            $content = trim(self::inner($li));
            // Убираем вложенный список из текста пункта.
            $content = trim((string) preg_replace('~<(ul|ol)\b[^>]*>.*?</\1>~isu', '', $content));

            $item = ['content' => $content];
            $childList = null;
            foreach ($li->childNodes as $child) {
                if ($child instanceof \DOMElement && in_array(strtolower($child->nodeName), ['ul', 'ol'], true)) {
                    $childList = $child;
                    break;
                }
            }
            if ($childList instanceof \DOMElement) {
                $nestedItems = self::items($childList);
                if ($nestedItems !== []) {
                    $item['items'] = $nestedItems;
                }
            }

            if ($content !== '' || isset($item['items'])) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private static function inner(\DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            $html .= $node->ownerDocument?->saveHTML($child) ?? '';
        }

        return $html;
    }
}
