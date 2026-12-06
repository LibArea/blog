<?php

declare(strict_types=1);

namespace Plugins\ReadingTime;

use App\Services\Plugins\AbstractPlugin;

/**
 * Пример плагина: добавляет оценку времени чтения к контенту поста
 * и небольшой бейдж в подвал через Hook API.
 */
final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        // Стили и бейдж — через точки расширения в шаблоне.
        $this->addAction('head.end', $this->styles(...));
        $this->addAction('footer.end', $this->footerNote(...));

        // Фильтр контента: prepend-строка времени чтения.
        $this->addFilter('post.content', $this->addReadingTime(...), 20);
    }

    public function styles(): void
    {
        echo '<style>'
            . '.reading-time{margin:0 0 18px;padding:8px 14px;border-radius:8px;'
            . 'background:var(--card);border:1px solid var(--border);color:var(--muted);font-size:.9rem;display:inline-block}'
            . '.plugin-credit{text-align:center;color:var(--muted);font-size:.8rem;padding:10px 0}'
            . '</style>';
    }

    public function footerNote(): void
    {
        echo '<div class="plugin-credit">Плагин «Время чтения» активен</div>';
    }

    /** @param array $post */
    public function addReadingTime(string $html, array $post = []): string
    {
        $words = $this->wordCount($html);
        if ($words === 0) {
            return $html;
        }

        $minutes = max(1, (int) ceil($words / 180));

        return '<div class="reading-time">⏱ Время чтения: ~' . $minutes . ' мин.</div>' . $html;
    }

    private function wordCount(string $html): int
    {
        $text = strip_tags($html);
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);

        return count($matches[0]);
    }
}