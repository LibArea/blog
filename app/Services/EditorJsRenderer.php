<?php

declare(strict_types=1);

namespace App\Services;

use App\Bootstrap\BaseContainer;
use App\Services\Hooks\HookManager;
use App\Services\Images\ImageProcessor;

/**
 * Рендер контента поста в формате EditorJS (JSON-массив блоков) в безопасный HTML.
 *
 * Текст блоков проходит через белый список inline-разметки (жирный, курсив,
 * ссылки, код и т.п.), всё остальное экранируется — в публичный HTML не попадает
 * произвольный ввод. Неизвестные блоки пропускаются.
 * Ссылки очищаются (разрешены http/https/относительные, mailto).
 */
final class EditorJsRenderer
{
    /** Разрешённые inline-теги внутри текста блоков. */
    private const INLINE_TAGS = ['b', 'strong', 'i', 'em', 'u', 's', 'del', 'code', 'mark', 'sub', 'sup'];

    private const MAX_LIST_DEPTH = 5;

    /** Порядковый номер заголовка в текущем документе (для анкоров оглавления). */
    private int $headingIndex = 0;

    /**
     * Хуки нужны только для блоков плагинов: подменяются в тестах,
     * в обычной работе берутся из контейнера при первом незнакомом блоке.
     */
    public function __construct(private readonly ?HookManager $hooks = null)
    {
    }

    /**
     * @param string $json данные из колонки post.content_json
     */
    public function render(string $json): string
    {
        $data = json_decode($json, true);

        if (!is_array($data) || !isset($data['blocks']) || !is_array($data['blocks'])) {
            return '';
        }

        $this->headingIndex = 0;

        $html = [];

        foreach ($data['blocks'] as $block) {
            if (!is_array($block)) {
                continue;
            }

            $type = (string) ($block['type'] ?? '');
            $dataB = $block['data'] ?? [];

            if (!is_array($dataB)) {
                continue;
            }

            $tunes = $block['tunes'] ?? [];

            $out = $this->renderBlock($type, $dataB, is_array($tunes) ? $tunes : []);
            if ($out !== null) {
                $html[] = $out;
            }
        }

        return implode("\n", $html);
    }

    /**
     * Заголовки документа для оглавления. Анкоры совпадают с id в render().
     *
     * @return array<int, array{anchor:string,text:string,level:int}>
     */
    public function headings(string $json): array
    {
        $data = json_decode($json, true);

        if (!is_array($data) || !isset($data['blocks']) || !is_array($data['blocks'])) {
            return [];
        }

        $items = [];
        $index = 0;

        foreach ($data['blocks'] as $block) {
            if (!is_array($block) || (string) ($block['type'] ?? '') !== 'header') {
                continue;
            }

            // Счётчик увеличивается на каждом заголовке — как и при рендере,
            // иначе анкоры разъедутся с id в HTML.
            $index++;

            $d = is_array($block['data'] ?? null) ? $block['data'] : [];
            $level = (int) ($d['level'] ?? 2);
            $level = in_array($level, [1, 2, 3, 4, 5, 6], true) ? $level : 2;

            $text = trim(html_entity_decode(
                strip_tags((string) ($d['text'] ?? '')),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            ));

            if ($text === '') {
                continue;
            }

            $items[] = [
                'anchor' => 'sec-' . $index,
                'text' => $text,
                'level' => $level,
            ];
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $d
     * @param array<string, mixed> $tunes
     */
    private function renderBlock(string $type, array $d, array $tunes = []): ?string
    {
        switch ($type) {
            case 'paragraph':
                $text = $this->rich((string) ($d['text'] ?? ''));

                return $text === '' ? null : '<p>' . $text . '</p>';

            case 'header':
                $level = (int) ($d['level'] ?? 2);
                $level = in_array($level, [1, 2, 3, 4, 5, 6], true) ? $level : 2;
                $anchor = 'sec-' . (++$this->headingIndex);

                return "<h{$level} id=\"{$anchor}\">" . $this->rich((string) ($d['text'] ?? '')) . "</h{$level}>";

            case 'list':
                $style = ($d['style'] ?? 'unordered') === 'ordered' ? 'ordered' : 'unordered';
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                if ($items === []) {
                    return null;
                }
                $tag = $style === 'ordered' ? 'ol' : 'ul';

                return "<{$tag}>" . $this->listItems($items, $style) . "</{$tag}>";

            case 'quote':
                $text = $this->rich((string) ($d['text'] ?? ''));
                if ($text === '') {
                    return null;
                }
                $caption = $this->rich((string) ($d['caption'] ?? ''));

                return '<blockquote>' . $text . ($caption !== '' ? '<cite>' . $caption . '</cite>' : '') . '</blockquote>';

            case 'code':
                return '<pre><code>' . $this->t((string) ($d['code'] ?? $d['text'] ?? '')) . '</code></pre>';

            case 'delimiter':
                return '<hr>';

            case 'checklist':
                $items = is_array($d['items'] ?? null) ? $d['items'] : [];
                $html = '<ul class="checklist">';
                $hasItems = false;
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $hasItems = true;
                    $checked = !empty($item['checked']) ? ' checked' : '';
                    $html .= '<li><label><input type="checkbox" disabled' . $checked . '> '
                        . $this->rich((string) ($item['text'] ?? '')) . '</label></li>';
                }
                $html .= '</ul>';

                return $hasItems ? $html : null;

            case 'image':
                $url = $this->cleanUrl((string) ($d['file']['url'] ?? $d['url'] ?? ''));
                if ($url === '') {
                    return null;
                }
                $caption = $this->t((string) ($d['caption'] ?? ''));

                // Настройки блока: «растянуть», рамка и подложка.
                $imageTunes = is_array($tunes['image'] ?? null) ? $tunes['image'] : [];
                $stretched = !empty($imageTunes['stretched']) || !empty($d['stretched']);
                $withBorder = !empty($imageTunes['withBorder']) || !empty($d['withBorder']);
                $withBackground = !empty($imageTunes['withBackground']) || !empty($d['withBackground']);

                $classes = ['image-block'];
                if ($stretched) {
                    $classes[] = 'image-stretched';
                }
                if ($withBorder) {
                    $classes[] = 'image-bordered';
                }
                if ($withBackground) {
                    $classes[] = 'image-background';
                }

                $src = ImageProcessor::variantPath($url, 1024);
                $srcset = ImageProcessor::srcset($url);
                $sizes = $stretched ? '(max-width: 767px) 100vw, 900px' : '(max-width: 767px) 100vw, 760px';

                return '<figure class="' . implode(' ', $classes) . '"><img src="' . $this->t($src) . '"'
                    . ($srcset !== '' ? ' srcset="' . $this->t($srcset) . '" sizes="' . $this->t($sizes) . '"' : '')
                    . ' alt="' . $caption . '" loading="lazy" decoding="async">'
                    . ($caption !== '' ? '<figcaption>' . $caption . '</figcaption>' : '') . '</figure>';

            case 'gallery':
                $images = [];
                foreach ((array) ($d['images'] ?? []) as $image) {
                    if (!is_array($image)) {
                        continue;
                    }
                    $url = $this->cleanUrl((string) ($image['url'] ?? $image['file']['url'] ?? ''));
                    if ($url === '') {
                        continue;
                    }
                    $images[] = [
                        'url' => $url,
                        'alt' => $this->t(trim((string) ($image['alt'] ?? ''))),
                    ];
                }

                if ($images === []) {
                    return null;
                }

                $html = '<div class="m-gallery' . (count($images) > 1 ? ' m-gallery-grid' : '') . '">';
                foreach (array_slice($images, 0, 24) as $image) {
                    $src = ImageProcessor::variantPath($image['url'], 640);
                    $srcset = ImageProcessor::srcset($image['url']);

                    // Картинка-ссылка на оригинал: по клику открывается полноразмерная версия.
                    $html .= '<figure class="m-gallery-item"><a href="' . $this->t($image['url']) . '" class="m-gallery-link">'
                        . '<img src="' . $this->t($src) . '"'
                        . ($srcset !== '' ? ' srcset="' . $this->t($srcset) . '" sizes="(max-width: 767px) 100vw, 320px"' : '')
                        . ' alt="' . $image['alt'] . '" loading="lazy" decoding="async"></a>'
                        . ($image['alt'] !== '' ? '<figcaption>' . $image['alt'] . '</figcaption>' : '')
                        . '</figure>';
                }

                return $html . '</div>';
            case 'linkTool':
            case 'link':
                $url = $this->cleanUrl((string) ($d['link'] ?? $d['url'] ?? ''));
                if ($url === '') {
                    return null;
                }
                $meta = is_array($d['meta'] ?? null) ? $d['meta'] : [];
                $linkTitle = $this->t((string) ($d['name'] ?? $meta['title'] ?? $url));

                return '<p class="link-tool"><a href="' . $this->t($url) . '" target="_blank" rel="noopener noreferrer">'
                    . $linkTitle . '</a></p>';

            case 'table':
                if (!is_array($d['content'] ?? null)) {
                    return null;
                }
                $html = '<table><tbody>';
                foreach ($d['content'] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $html .= '<tr>';
                    foreach ($row as $cell) {
                        $html .= '<td>' . $this->rich((string) $cell) . '</td>';
                    }
                    $html .= '</tr>';
                }
                $html .= '</tbody></table>';

                return $html;

            case 'raw':
                // Вставка произвольного HTML — не выводим, чтобы не нарушать безопасность.
                return null;

            default:
                // Блок плагина: он сам решает, как его показать.
                $rendered = $this->hooks()->applyFilters('editor.block.render', null, $type, $d);

                return is_string($rendered) && $rendered !== '' ? $rendered : null;
        }
    }

    /**
     * Хуки: переданные явно (тесты) или из контейнера (обычный запрос).
     */
    private function hooks(): HookManager
    {
        return $this->hooks ?? BaseContainer::instance()->hooks();
    }

    /**
     * Пункты списка. В новом инструменте EditorJS пункт — объект
     * {content, meta, items}, где items — вложенный список.
     *
     * @param array<int, mixed> $items
     */
    private function listItems(array $items, string $style, int $depth = 0): string
    {
        if ($depth > self::MAX_LIST_DEPTH) {
            return '';
        }

        $html = '';
        $tag = $style === 'ordered' ? 'ol' : 'ul';

        foreach ($items as $item) {
            if (is_array($item)) {
                $text = $this->rich((string) ($item['content'] ?? ''));
                $children = is_array($item['items'] ?? null) ? $item['items'] : [];
            } else {
                $text = $this->rich((string) $item);
                $children = [];
            }

            $html .= '<li>' . $text;
            if ($children !== []) {
                $html .= "<{$tag}>" . $this->listItems($children, $style, $depth + 1) . "</{$tag}>";
            }
            $html .= '</li>';
        }

        return $html;
    }

    /**
     * Inline-разметка из EditorJS: разрешаем только безопасные теги,
     * остальное превращаем в текст.
     */
    private function rich(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (!str_contains($value, '<')) {
            return $this->t($value);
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
            return $this->t($value);
        }

        return $this->sanitize($root);
    }

    /** Рекурсивная очистка узлов: разрешённые теги сохраняем, остальные — как текст. */
    private function sanitize(\DOMNode $node): string
    {
        $html = '';

        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $html .= $this->t((string) $child->nodeValue);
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
                $href = $this->cleanUrl((string) $child->getAttribute('href'));
                if ($href === '') {
                    $html .= $this->sanitize($child);
                    continue;
                }
                $html .= '<a href="' . $this->t($href) . '" target="_blank" rel="noopener noreferrer">'
                    . $this->sanitize($child) . '</a>';
                continue;
            }

            if (!in_array($tag, self::INLINE_TAGS, true)) {
                $html .= $this->sanitize($child);
                continue;
            }

            $html .= "<{$tag}>" . $this->sanitize($child) . "</{$tag}>";
        }

        return $html;
    }

    /** Экранирование текста. */
    private function t(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Очистка URL: только http/https/mailto/относительные. */
    private function cleanUrl(string $url): string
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
}
