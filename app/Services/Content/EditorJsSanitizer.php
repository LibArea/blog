<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Services\EditorJs\EmbedResolver;
use App\Services\EditorJs\Sanitizer\BlockRule;
use App\Services\EditorJs\Sanitizer\ChecklistRule;
use App\Services\EditorJs\Sanitizer\EmbedRule;
use App\Services\EditorJs\Sanitizer\GalleryRule;
use App\Services\EditorJs\Sanitizer\ImageRule;
use App\Services\EditorJs\Sanitizer\LinkRule;
use App\Services\EditorJs\Sanitizer\ListRule;
use App\Services\EditorJs\Sanitizer\EntryLinkRule;
use App\Services\EditorJs\Sanitizer\TableRule;
use App\Services\EditorJs\Sanitizer\TextRule;
use App\Services\EditorJs\TextSanitizer;
use App\Services\Hooks\Hooks;
use App\Services\Hooks\HookManager;

/**
 * Проверка и нормализация контента EditorJS перед сохранением.
 *
 * Рендерер и так собирает HTML по белому списку, но в базе не должно
 * оставаться мусора: неизвестных блоков, скриптов в подписях, ссылок
 * вроде javascript: и полей неожиданной формы.
 *
 * Очистка каждого типа блока — в отдельных правилах (App\Services\EditorJs\Sanitizer).
 */
final class EditorJsSanitizer
{
    /** Предельный размер JSON и число блоков. */
    public const MAX_BYTES = 524288;
    public const MAX_BLOCKS = 500;

    /** Разрешённые типы блоков. */
    private const TYPES = [
        'paragraph', 'header', 'list', 'quote', 'code', 'checklist',
        'image', 'gallery', 'table', 'delimiter', 'linkTool', 'link', 'postLink', 'embed',
    ];

    /** @var list<BlockRule>|null */
    private ?array $rules = null;

    /**
     * Хуки для блоков плагинов: подменяются в тестах, в обычной работе
     * берутся из контейнера при первом незнакомом типе.
     */
    public function __construct(private readonly ?HookManager $hooks = null)
    {
    }

    /**
     * Вернуть очищенный JSON или null, если контент непригоден.
     */
    public function sanitize(string $json): ?string
    {
        return $this->sanitizeChecked($json)['json'];
    }

    /**
     * Проверить и очистить контент с причиной отказа:
     * empty | too_big | too_many_blocks | invalid | no_blocks.
     *
     * @return array{json: ?string, error: ?string}
     */
    public function sanitizeChecked(string $json): array
    {
        if ($json === '') {
            return ['json' => null, 'error' => 'empty'];
        }
        if (strlen($json) > self::MAX_BYTES) {
            return ['json' => null, 'error' => 'too_big'];
        }

        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['blocks']) || !is_array($data['blocks'])) {
            return ['json' => null, 'error' => 'invalid'];
        }

        $rawBlocks = array_values($data['blocks']);
        if (count($rawBlocks) > self::MAX_BLOCKS) {
            return ['json' => null, 'error' => 'too_many_blocks'];
        }

        $blocks = [];
        foreach ($rawBlocks as $block) {
            $clean = $this->block($block);
            if ($clean !== null) {
                $blocks[] = $clean;
            }
        }

        if ($blocks === []) {
            // Пустой список блоков — это пустое содержимое (черновик без текста),
            // а вот блоки, которые все оказались непригодны, — ошибка.
            return ['json' => null, 'error' => $rawBlocks === [] ? null : 'no_blocks'];
        }

        return [
            'json' => (string) json_encode(
                ['time' => (int) ($data['time'] ?? time()), 'blocks' => $blocks, 'version' => (string) ($data['version'] ?? '')],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            'error' => null,
        ];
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

        $clean = null;
        foreach ($this->rules() as $rule) {
            if ($rule->supports($type)) {
                $clean = $rule->sanitize($type, $data);
                break;
            }
        }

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
                        static fn ($value) => is_bool($value) ? $value : (is_scalar($value) ? TextSanitizer::text((string) $value, 100) : null),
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

        $clean = $this->hooks()->applyFilters(Hooks::FILTER_EDITOR_BLOCK_DATA, null, $type, $data);

        if (!is_array($clean) || $clean === []) {
            return null;
        }

        return ['type' => $type, 'data' => $clean];
    }

    /** Хуки: переданные явно (тесты) или из контейнера (обычный запрос). */
    private function hooks(): HookManager
    {
        return $this->hooks ?? new HookManager();
    }

    /** @return list<BlockRule> */
    private function rules(): array
    {
        return $this->rules ??= [
            new TextRule(),
            new ListRule(),
            new ChecklistRule(),
            new ImageRule(),
            new GalleryRule(),
            new TableRule(),
            new LinkRule(),
            new EntryLinkRule(),
            new EmbedRule(new EmbedResolver($this->hooks ?? new HookManager())),
        ];
    }
}
