<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Построчное сравнение версии поста с текущим состоянием.
 *
 * Сравниваются текстовые поля и блоки контента по порядку: добавленные,
 * удалённые и изменённые места. Полноценный LCS не нужен — история версий
 * служит для быстрого ответа «что поменялось».
 */
final class RevisionDiff
{
    /**
     * @param array<string, mixed> $from старая версия
     * @param array<string, mixed> $to новое состояние
     * @return array<int, array{label: string, type: string, from: string, to: string}>
     */
    public function compare(array $from, array $to): array
    {
        $rows = [];

        $translator = \App\Services\I18n\TranslatorService::instance();
        $fields = [
            'title' => $translator->t('admin.revision_field_title'),
            'excerpt' => $translator->t('admin.revision_field_excerpt'),
            'seo_title' => $translator->t('admin.revision_field_seo_title'),
            'seo_description' => $translator->t('admin.revision_field_seo_description'),
        ];

        foreach ($fields as $key => $label) {
            $a = trim((string) ($from[$key] ?? ''));
            $b = trim((string) ($to[$key] ?? ''));

            if ($a !== $b) {
                $rows[] = ['label' => $label, 'type' => 'changed', 'from' => $a, 'to' => $b];
            }
        }

        $blocksA = $this->blocks((string) ($from['content_json'] ?? ''));
        $blocksB = $this->blocks((string) ($to['content_json'] ?? ''));

        $total = max(count($blocksA), count($blocksB));

        for ($i = 0; $i < $total; $i++) {
            $a = $blocksA[$i] ?? null;
            $b = $blocksB[$i] ?? null;
            $label = $translator->t('admin.revision_block', ['number' => $i + 1]);

            if ($a === null) {
                $rows[] = ['label' => $label, 'type' => 'added', 'from' => '', 'to' => $this->describe($b)];
                continue;
            }

            if ($b === null) {
                $rows[] = ['label' => $label, 'type' => 'removed', 'from' => $this->describe($a), 'to' => ''];
                continue;
            }

            if (json_encode($a) === json_encode($b)) {
                continue;
            }

            $rows[] = [
                'label' => $label,
                'type' => 'changed',
                'from' => $this->describe($a),
                'to' => $this->describe($b),
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function blocks(string $json): array
    {
        $data = json_decode($json, true);

        return is_array($data) && isset($data['blocks']) && is_array($data['blocks'])
            ? array_values(array_filter($data['blocks'], 'is_array'))
            : [];
    }

    /**
     * @param array<string, mixed>|null $block
     */
    private function describe(?array $block): string
    {
        if ($block === null) {
            return '';
        }

        $type = (string) ($block['type'] ?? 'block');
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];

        $text = $data['text']
            ?? $data['caption']
            ?? $data['code']
            ?? $data['title']
            ?? (is_array($data['file'] ?? null) ? ($data['file']['url'] ?? '') : '');

        $text = trim(strip_tags((string) $text));
        $text = $text === '' ? '' : ' — ' . mb_substr($text, 0, 160);

        return $type . $text;
    }
}
