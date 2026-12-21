<?php

declare(strict_types=1);

namespace Plugins\FooterNote;

use App\Services\Hooks\Hooks;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginAssets;

/**
 * Пример плагина с настройками: строка над подвалом сайта.
 *
 * Демонстрирует сразу три вещи из API плагинов: точку расширения
 * `footer.before`, собственные стили через `head.end` и страницу
 * настроек, собранную ядром по описанию полей в манифесте.
 */
final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        $this->addAction(Hooks::HEAD_END, $this->styles(...));
        $this->addAction(Hooks::FOOTER_BEFORE, $this->note(...));
    }

    /** Подключение стилей плагина из его assets. */
    public function styles(): void
    {
        $slug = $this->slug();
        if ($slug === '') {
            return;
        }

        $url = PluginAssets::url($slug, 'footer-note.css', $this->meta);
        if ($url !== '') {
            echo '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        }
    }

    /** Строка над подвалом: печатается только если включена и не пуста. */
    public function note(): void
    {
        $settings = $this->settings();

        if (!$settings->get('enabled')) {
            return;
        }

        $text = trim((string) $settings->get('text', ''));
        if ($text === '') {
            return;
        }

        $align = (string) $settings->get('align', 'left');
        $align = in_array($align, ['left', 'center', 'right'], true) ? $align : 'left';

        echo '<div class="m-outro m-outro-' . $align . '"><div class="m-wrap m-outro-inner">'
            . nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
            . '</div></div>';
    }
}
