<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Bootstrap\BaseContainer;
use App\Services\Hooks\HookManager;

/**
 * Проверка и нормализация контента EditorJS перед сохранением.
 *
 * Рендерер и так собирает HTML по белому списку, но в базе не должно
 * оставаться мусора: неизвестных блоков, скриптов в подписях, ссылок
 * вроде javascript: и полей неожиданной формы.
 */
final class EditorJsSanitizer
{
    /**
     * Хуки для блоков плагинов: подменяются в тестах, в обычной работе
     * берутся из контейнера при первом незнакомом типе.
     */
    public function __construct(private readonly ?HookManager $hooks = null)
    {
    }

    /** Предельный размер JSON и число блоков. */
    private const MAX_BYTES = 524288;
    private const MAX_BLOCKS = 500;
    private const MAX_TEXT = 20000;
    private const MAX_CAPTION = 500;
    private const MAX_GALLERY = 24;

    /** Разрешённые типы блоков. */
    private const TYPES = [
        'paragraph', 'header', 'list', 'quote', 'code', 'checklist',
        'image', 'gallery', 'table', 'delimiter', 'linkTool', 'link',
    ];

    /**
     * Вернуть очищенный JSON или null, если контент непригоден.
     */
    public function sanitize(string $json): ?string
    {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['blocks']) || !is_array($data['blocks'])) {
            return null;
        }

        $blocks = [];

        foreach (array_slice(array_values($data['blocks']), 0, self::MAX_BLOCKS) as $block) {
            $clean = $this->block($block);
            if ($clean !== null) {
                $blocks[] = $clean;
            }
        }

        if ($blocks === []) {
            return null;
        }

        return (string) json_encode(
            ['time' => (int) ($data['time'] ?? time()), 'blocks' => $blocks, 'version' => (string) ($data['version'] ?? '')],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * @param mixed $block
     * @return array<string, mixed>|null
     */
    private function block(mixed $block): ?array
    {
        if (!is_array($block)) {
            return null;
        }

        $type = (string) ($block['type'] ?? '');
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];

        if (!in_array($type, self::TYPES, true)) {
            return $this->pluginBlock($type, $data);
        }

        $clean = match ($type) {
            'paragraph', 'header', 'quote', 'code', 'delimiter' => $this->textBlock($type, $data),
            'list' => $this->listBlock($data),
            'checklist' => $this->checklistBlock($data),
            'image' => $this->imageBlock($data),
            'gallery' => $this->galleryBlock($data),
            'table' => $this->tableBlock($data),
            'linkTool', 'link' => $this->linkBlock($data),
        };

        if ($clean === null) {
            return null;
        }

        // Пустой абзац или заголовок EditorJS при загрузке отбрасывает сам
        // («saved data is invalid»), поэтому такие блоки не сохраняем.
        if (in_array($type, ['paragraph', 'header', 'quote', 'code'], true)
            && trim((string) ($clean['text'] ?? $clean['code'] ?? '')) === ''
        ) {
            return null;
        }

        $out = ['type' => $type, 'data' => $clean];

        if (is_array($block['tunes'] ?? null)) {
            $tunes = [];
            foreach (['image', 'text', 'header', 'list'] as $group) {
                if (is_array($block['tunes'][$group] ?? null)) {
                    $tunes[$group] = array_map(
                        fn ($value) => is_bool($value) ? $value : (is_scalar($value) ? $this->text((string) $value, 100) : null),
                        $block['tunes'][$group]
                    );
                }
            }
            if ($tunes !== []) {
                $out['tunes'] = $tunes;
            }
        }

        return $out;
    }

    /**
     * Блок плагина: тип неизвестен ядру, поэтому данные проверяет сам плагин.
     *
     * Фильтр `editor.block.data` получает `(null, $type, $data)` и возвращает
     * очищенный массив данных либо null — тогда блок отбрасывается. Плагин
     * отвечает за схему своего блока: ядро не знает, какие там поля.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function pluginBlock(string $type, array $data): ?array
    {
        if ($type === '') {
            return null;
        }

        $clean = $this->hooks()->applyFilters('editor.block.data', null, $type, $data);

        if (!is_array($clean) || $clean === []) {
            return null;
        }

        return ['type' => $type, 'data' => $clean];
    }

    /** Хуки: переданные явно (тесты) или из контейнера (обычный запрос). */
    private function hooks(): HookManager
    {
        return $this->hooks ?? BaseContainer::instance()->hooks();
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function textBlock(string $type, array $data): array
    {
        if ($type === 'delimiter') {
            return [];
        }

        if ($type === 'code') {
            return ['code' => $this->text((string) ($data['code'] ?? $data['text'] ?? ''), self::MAX_TEXT)];
        }

        $out = ['text' => $this->text((string) ($data['text'] ?? ''), self::MAX_TEXT)];

        if ($type === 'header' && isset($data['level'])) {
            $level = (int) $data['level'];
            $out['level'] = in_array($level, [1, 2, 3, 4, 5, 6], true) ? $level : 2;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function listBlock(array $data): ?array
    {
        $items = $data['items'] ?? null;
        if (!is_array($items) || $items === []) {
            return null;
        }

        $clean = [];
        foreach (array_slice($items, 0, 200) as $item) {
            if (is_array($item)) {
                $content = $this->text((string) ($item['content'] ?? ''), self::MAX_TEXT);
                if ($content !== '') {
                    $clean[] = ['content' => $content];
                }
                continue;
            }
            $text = $this->text((string) $item, self::MAX_TEXT);
            if ($text !== '') {
                $clean[] = $text;
            }
        }

        if ($clean === []) {
            return null;
        }

        return [
            'style' => in_array((string) ($data['style'] ?? ''), ['ordered', 'unordered'], true)
                ? (string) $data['style']
                : 'unordered',
            'items' => $clean,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function checklistBlock(array $data): ?array
    {
        $items = $data['items'] ?? null;
        if (!is_array($items) || $items === []) {
            return null;
        }

        $clean = [];
        foreach (array_slice($items, 0, 200) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = $this->text((string) ($item['text'] ?? ''), self::MAX_TEXT);
            if ($text === '') {
                continue;
            }
            $clean[] = ['text' => $text, 'checked' => !empty($item['checked'])];
        }

        return $clean === [] ? null : ['items' => $clean];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function imageBlock(array $data): ?array
    {
        $url = $this->url((string) ($data['file']['url'] ?? $data['url'] ?? ''));
        if ($url === '') {
            return null;
        }

        $block = [
            'file' => ['url' => $url],
            'caption' => $this->text((string) ($data['caption'] ?? ''), self::MAX_CAPTION),
        ];

        // Настройки блока изображения: инструмент хранит их в data, а не в tunes.
        foreach (['stretched', 'withBorder', 'withBackground'] as $flag) {
            if (!empty($data[$flag])) {
                $block[$flag] = true;
            }
        }

        return $block;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function galleryBlock(array $data): ?array
    {
        $images = $data['images'] ?? null;
        if (!is_array($images)) {
            return null;
        }

        $clean = [];
        foreach (array_slice($images, 0, self::MAX_GALLERY) as $image) {
            if (!is_array($image)) {
                continue;
            }
            $url = $this->url((string) ($image['url'] ?? $image['file']['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $clean[] = ['url' => $url, 'alt' => $this->text((string) ($image['alt'] ?? ''), 255)];
        }

        return $clean === [] ? null : ['images' => $clean];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function tableBlock(array $data): ?array
    {
        $content = $data['content'] ?? null;
        if (!is_array($content) || $content === []) {
            return null;
        }

        $rows = [];
        foreach (array_slice($content, 0, 100) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = array_map(
                fn ($cell) => $this->text((string) $cell, 1000),
                array_slice(array_values($row), 0, 20)
            );
        }

        return $rows === [] ? null : ['content' => $rows, 'withHeadings' => !empty($data['withHeadings'])];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function linkBlock(array $data): ?array
    {
        $link = $this->url((string) ($data['link'] ?? ''));
        if ($link === '') {
            return null;
        }

        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];

        return [
            'link' => $link,
            'meta' => [
                'title' => $this->text((string) ($meta['title'] ?? ''), 300),
                'description' => $this->text((string) ($meta['description'] ?? ''), 500),
                'image' => ['url' => $this->url((string) ($meta['image']['url'] ?? ''))],
            ],
        ];
    }

    /** Очистить текст: убрать управляющие символы, обрезать длину. */
    private function text(string $value, int $limit): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        $value = str_replace("\r\n", "\n", $value);

        return mb_substr(trim($value), 0, $limit);
    }

    /** Разрешены только http(s) и относительные адреса. */
    private function url(string $value): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 2048) {
            return '';
        }

        $value = htmlspecialchars_decode($value, ENT_QUOTES);

        if (str_contains($value, "\n") || str_contains($value, "\r")) {
            return '';
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) && !preg_match('#^https?://#i', $value)) {
            return '';
        }

        if (!preg_match('#^(/|\.\.?/|https?://)#i', $value)) {
            return '';
        }

        return $value;
    }
}
