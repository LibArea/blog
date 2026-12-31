<?php

declare(strict_types=1);

namespace App\Services\Markdown;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Преобразование содержимого EditorJS в Markdown.
 *
 * Нужен для экспорта записи: блог без возможности забрать текст
 * ощущается запертым. Ничего не меняет, только читает.
 */
final class EditorJsToMarkdown
{
    /** @var array<int, string> Маркеры списка по уровням вложенности. */
    private const LIST_MARKERS = ['-', '*', '+'];

    public function convert(string $json): string
    {
        $data = json_decode($json, true);

        if (!is_array($data) || !isset($data['blocks']) || !is_array($data['blocks'])) {
            // Не JSON — возможно, это уже HTML (старые записи).
            return trim(strip_tags($json));
        }

        $parts = [];

        foreach ($data['blocks'] as $block) {
            if (!is_array($block)) {
                continue;
            }

            $markdown = $this->block((string) ($block['type'] ?? ''), (array) ($block['data'] ?? []));
            if ($markdown !== '') {
                $parts[] = $markdown;
            }
        }

        return trim(implode("\n\n", $parts));
    }

    /** @param array<string, mixed> $data */
    private function block(string $type, array $data): string
    {
        return match ($type) {
            'paragraph' => trim($this->inline((string) ($data['text'] ?? ''))),
            'header' => $this->header($data),
            'list' => $this->listBlock($data),
            'checklist' => $this->checklist($data),
            'quote' => $this->quote($data),
            'code' => $this->code($data),
            'table' => $this->table($data),
            'image' => $this->image($data),
            'gallery' => $this->gallery($data),
            'postLink' => $this->postLink($data),
            'delimiter' => '---',
            'linkTool', 'link' => $this->link($data),
            'embed' => $this->embed($data),
            'raw' => trim((string) ($data['html'] ?? '')),
            default => '',
        };
    }

    /** @param array<string, mixed> $data */
    private function header(array $data): string
    {
        $level = (int) ($data['level'] ?? 2);
        $level = max(1, min(6, $level));

        return str_repeat('#', $level) . ' ' . trim($this->inline((string) ($data['text'] ?? '')));
    }

    /** @param array<string, mixed> $data */
    private function listBlock(array $data): string
    {
        $ordered = ($data['style'] ?? 'unordered') === 'ordered';
        $items = (array) ($data['items'] ?? []);

        return $this->listItems($items, $ordered, 0);
    }

    /**
     * @param array<int, mixed> $items
     */
    private function listItems(array $items, bool $ordered, int $depth): string
    {
        $lines = [];
        $number = 1;

        foreach ($items as $item) {
            if (is_array($item)) {
                // EditorJS хранит вложенность как {content, items, meta}.
                $text = $this->inline((string) ($item['content'] ?? ''));
                $marker = $ordered ? $number++ . '.' : self::LIST_MARKERS[$depth % 3];
                $prefix = str_repeat('   ', $depth);
                $lines[] = $prefix . $marker . ' ' . $text;

                $children = (array) ($item['items'] ?? []);
                if ($children !== []) {
                    $lines[] = $this->listItems($children, $ordered, $depth + 1);
                }
            } else {
                $text = $this->inline((string) $item);
                $marker = $ordered ? $number++ . '.' : self::LIST_MARKERS[$depth % 3];
                $lines[] = str_repeat('   ', $depth) . $marker . ' ' . $text;
            }
        }

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $data */
    private function checklist(array $data): string
    {
        $lines = [];

        foreach ((array) ($data['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $box = !empty($item['checked']) ? '[x]' : '[ ]';
            $lines[] = '- ' . $box . ' ' . $this->inline((string) ($item['text'] ?? ''));
        }

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $data */
    private function quote(array $data): string
    {
        $text = trim($this->inline((string) ($data['text'] ?? '')));
        $caption = trim((string) ($data['caption'] ?? ''));

        if ($text === '') {
            return '';
        }

        $quoted = implode("\n", array_map(
            static fn (string $line): string => '> ' . $line,
            explode("\n", $text)
        ));

        return $caption !== '' ? $quoted . "\n>\n> — " . $this->inline($caption) : $quoted;
    }

    /** @param array<string, mixed> $data */
    private function code(array $data): string
    {
        $code = (string) ($data['code'] ?? '');
        $lines = explode("\n", $code);
        $longest = 0;
        foreach ($lines as $line) {
            if (preg_match_all('/`+/', $line, $matches) > 0) {
                foreach ($matches[0] as $run) {
                    $longest = max($longest, strlen((string) $run));
                }
            }
        }
        $fence = str_repeat('`', max(3, $longest + 1));

        $language = strtolower(trim((string) ($data['language'] ?? '')));
        if (preg_match('/^[a-z0-9_+#.-]{1,20}$/', $language) !== 1) {
            $language = '';
        }

        return $fence . $language . "\n" . rtrim($code, "\n") . "\n" . $fence;
    }

    /** @param array<string, mixed> $data */
    private function table(array $data): string
    {
        $rows = (array) ($data['content'] ?? []);
        if ($rows === []) {
            return '';
        }

        $clean = [];
        foreach ($rows as $row) {
            $clean[] = array_map(
                fn (mixed $cell): string => trim(str_replace('|', '\\|', $this->inline((string) $cell))),
                (array) $row
            );
        }

        $width = max(array_map('count', $clean));
        $header = array_pad($clean[0], $width, '');
        $lines = ['| ' . implode(' | ', $header) . ' |'];
        $lines[] = '| ' . implode(' | ', array_fill(0, $width, '---')) . ' |';

        foreach (array_slice($clean, 1) as $row) {
            $lines[] = '| ' . implode(' | ', array_pad($row, $width, '')) . ' |';
        }

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $data */
    private function image(array $data): string
    {
        $file = (array) ($data['file'] ?? []);
        $url = trim((string) ($file['url'] ?? ''));
        if ($url === '') {
            return '';
        }

        $alt = trim((string) ($data['caption'] ?? ''));
        $alt = trim(strip_tags($alt));
        $caption = trim(strip_tags((string) ($data['caption'] ?? '')));

        $md = '![' . $alt . '](' . $url . ')';

        return $caption !== '' ? $md . "\n\n*" . $caption . '*' : $md;
    }

    /** @param array<string, mixed> $data */
    private function gallery(array $data): string
    {
        $parts = [];
        foreach ((array) ($data['images'] ?? []) as $image) {
            if (!is_array($image)) {
                continue;
            }
            $file = is_array($image['file'] ?? null) ? $image['file'] : [];
            $url = trim((string) ($image['url'] ?? $file['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $alt = trim(strip_tags((string) ($image['alt'] ?? '')));
            $caption = trim(strip_tags((string) ($image['caption'] ?? '')));
            $md = '![' . $alt . '](' . $url . ')';
            if ($caption !== '' && $caption !== $alt) {
                $md .= "\n\n*" . $caption . '*';
            }
            $parts[] = $md;
        }

        return implode("\n\n", $parts);
    }

    /** @param array<string, mixed> $data */
    private function postLink(array $data): string
    {
        $url = trim((string) ($data['url'] ?? ''));
        if ($url === '') {
            return '';
        }
        $title = trim((string) ($data['title'] ?? ''));
        $md = '[' . ($title !== '' ? $title : $url) . '](' . $url . ')';
        $excerpt = trim((string) ($data['excerpt'] ?? ''));
        if ($excerpt !== '') {
            $md .= "\n\n" . $excerpt;
        }

        return $md;
    }

    /** @param array<string, mixed> $data */
    private function link(array $data): string
    {
        $url = trim((string) ($data['link'] ?? ''));
        if ($url === '') {
            return '';
        }

        $meta = (array) ($data['meta'] ?? []);
        $title = trim((string) ($meta['title'] ?? ''));
        $description = trim((string) ($meta['description'] ?? ''));

        if ($title === '') {
            return '<' . $url . '>';
        }

        $md = '[' . $title . '](' . $url . ')';

        return $description !== '' ? $md . "\n\n> " . $description : $md;
    }

    /** @param array<string, mixed> $data */
    private function embed(array $data): string
    {
        $url = trim((string) ($data['url'] ?? ''));
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
            return '';
        }

        return '<' . $url . '>';
    }

    /** Инлайн-разметка HTML → Markdown. */
    public function inline(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = null;
        foreach ($doc->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'div') {
                $root = $child;
                break;
            }
        }

        return trim($this->nodes($root ?? $doc));
    }

    private function nodes(DOMNode $node): string
    {
        $out = '';

        foreach ($node->childNodes as $child) {
            $out .= $this->node($child);
        }

        return $out;
    }

    private function node(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->nodeValue ?? '';
        }

        if (!$node instanceof DOMElement) {
            return '';
        }

        $inner = $this->nodes($node);

        return match (strtolower($node->tagName)) {
            'b', 'strong' => '**' . $inner . '**',
            'i', 'em' => '*' . $inner . '*',
            'code' => '`' . $inner . '`',
            's', 'strike', 'del' => '~~' . $inner . '~~',
            'a' => $this->linkNode($node, $inner),
            'br' => "  \n",
            'p', 'div' => $inner . "\n\n",
            default => $inner,
        };
    }

    private function linkNode(DOMElement $node, string $inner): string
    {
        $href = trim($node->getAttribute('href'));
        if ($href === '') {
            return $inner;
        }

        return '[' . ($inner !== '' ? $inner : $href) . '](' . $href . ')';
    }
}
