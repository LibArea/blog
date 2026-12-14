<?php

declare(strict_types=1);

namespace Plugins\FooterNote;

use App\Services\Hooks\Hooks;

use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginSettings;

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

    /** Инлайн-стили получают nonce текущей CSP-политики (style-src без 'unsafe-inline'). */
    public function styles(): void
    {
        $nonce = htmlspecialchars(\App\Services\Security\Csp::nonce(), ENT_QUOTES, 'UTF-8');

        echo '<style nonce="' . $nonce . '">'
            . '.m-outro{padding:8px 0 28px}'
            . '.m-outro-inner{color:var(--m-muted);font-size:14px;line-height:1.65;max-width:44em}'
            . '.m-outro-center .m-outro-inner{margin:0 auto;text-align:center}'
            . '.m-outro-right .m-outro-inner{margin-left:auto;text-align:right}'
            . '</style>';
    }

    /** Строка над подвалом: печатается только если включена и не пуста. */
    public function note(): void
    {
        $settings = PluginSettings::for($this->slug());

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

    private function slug(): string
    {
        return (string) ($this->meta['slug'] ?? 'footer-note');
    }
}