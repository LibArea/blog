<?php

declare(strict_types=1);

namespace Plugins\ShareButtons;

use App\Services\Hooks\Hooks;
use App\Services\Http\Url;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginAssets;
use App\Services\Plugins\PluginSettings;
use App\Services\Plugins\PluginText;

/**
 * Кнопки «Поделиться» под статьёй.
 *
 * Чистые ссылки (без внешних JS-виджетов): Telegram, VK, WhatsApp
 * и копирование адреса в буфер обмена. Сети и заголовок задаются
 * в настройках плагина. Работает через точки расширения:
 *   - post.content.after — сам блок кнопок (получает $post);
 *   - head.end — стили из assets плагина;
 *   - footer.end — подключение JS для кнопки «копировать».
 */
final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        $this->addAction(Hooks::ENTRY_CONTENT_AFTER, $this->shareBlock(...));
        $this->addAction(Hooks::HEAD_END, $this->styles(...));
        $this->addAction(Hooks::FOOTER_END, $this->scripts(...));
    }

    /** Блок кнопок под содержимым статьи. */
    public function shareBlock(mixed $post): void
    {
        if (!is_array($post) || empty($post['slug'])) {
            return;
        }

        $settings = PluginSettings::for($this->slug());

        $url = Url::absolute(Url::post((string) $post['slug']));
        $title = (string) ($post['title'] ?? '');
        $heading = trim((string) $settings->get('heading', ''));
        $networks = [];

        $networks['telegram'] = $settings->get('telegram', true);
        $networks['vk'] = $settings->get('vk', true);
        $networks['whatsapp'] = $settings->get('whatsapp', true);
        $networks['ok'] = $settings->get('ok', true);
        $copy = $settings->get('copy', true);

        $hasAny = $networks['telegram'] || $networks['vk'] || $networks['whatsapp'] || $networks['ok'] || $copy;
        if (!$hasAny) {
            return;
        }

        echo '<div class="sb-share" data-sb-url="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        if ($heading !== '') {
            echo '<span class="sb-label">' . htmlspecialchars($heading, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
        }
        echo '<div class="sb-list">';

        if ($networks['telegram']) {
            echo '<a class="sb-btn" href="https://t.me/share/url?url=' . rawurlencode($url)
                . '&text=' . rawurlencode(mb_substr($title, 0, 200))
                . '" target="_blank" rel="noopener nofollow" aria-label="Telegram">Telegram</a>';
        }
        if ($networks['vk']) {
            $aria = htmlspecialchars(PluginText::translate($this->slug(), 'plugin.share-buttons.aria_vk'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            echo '<a class="sb-btn" href="https://vk.com/share.php?url=' . rawurlencode($url)
                . '&title=' . rawurlencode(mb_substr($title, 0, 200))
                . '" target="_blank" rel="noopener nofollow" aria-label="' . $aria . '">VK</a>';
        }
        if ($networks['ok']) {
            $aria = htmlspecialchars(PluginText::translate($this->slug(), 'plugin.share-buttons.aria_ok'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            echo '<a class="sb-btn" href="https://connect.ok.ru/offer?url=' . rawurlencode($url)
                . '&title=' . rawurlencode(mb_substr($title, 0, 200))
                . '" target="_blank" rel="noopener nofollow" aria-label="' . $aria . '">ОК</a>';
        }
        if ($networks['whatsapp']) {
            echo '<a class="sb-btn" href="https://wa.me/?text=' . rawurlencode(mb_substr($title, 0, 200) . ' ' . $url)
                . '" target="_blank" rel="noopener nofollow" aria-label="WhatsApp">WhatsApp</a>';
        }
        if ($copy) {
            $copyLabel = htmlspecialchars(PluginText::translate($this->slug(), 'plugin.share-buttons.copy'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $copiedLabel = htmlspecialchars(PluginText::translate($this->slug(), 'plugin.share-buttons.copied'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            echo '<button type="button" class="sb-btn" data-sb-copy data-sb-copy-label="' . $copyLabel . '" data-sb-copied-label="' . $copiedLabel . '">' . $copyLabel . '</button>';
        }

        echo '</div></div>';
    }

    /** Подключение стилей плагина из его assets. */
    public function styles(): void
    {
        $slug = $this->slug();
        if ($slug === '') {
            return;
        }

        $url = PluginAssets::url($slug, 'share-buttons.css', $this->meta);
        if ($url !== '') {
            echo '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        }
    }

    /** JS для кнопки копирования в буфер обмена. */
    public function scripts(): void
    {
        echo '<script src="' . htmlspecialchars(PluginAssets::url($this->slug(), 'share.js', $this->meta), ENT_QUOTES, 'UTF-8') . '"></script>';
    }

}
