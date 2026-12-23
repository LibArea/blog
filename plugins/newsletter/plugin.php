<?php

declare(strict_types=1);

namespace Plugins\Newsletter;

use App\Bootstrap\BaseContainer;
use App\Services\Hooks\Hooks;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginAssets;

/**
 * E-mail-рассылка: подписка с подтверждением адреса и ручные выпуски из админки.
 *
 * Письма уходят только по кнопке администратора; очередь разгребает
 * обслуживание (cron или автозапуск после запроса) через хук maintenance.tick.
 */
final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        $this->addAction(Hooks::HEAD_END, $this->styles(...));
        $this->addAction(Hooks::SUBSCRIBE_AFTER, $this->subscribeForm(...));
        $this->addAction(Hooks::MAINTENANCE_TICK, $this->processQueue(...));
    }

    /** Стили формы подписки на странице /subscribe. */
    public function styles(): void
    {
        $slug = $this->slug();
        if ($slug === '') {
            return;
        }

        $url = PluginAssets::url($slug, 'newsletter.css', $this->meta);
        if ($url !== '') {
            echo '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        }
    }

    /** Форма подписки в блоке после списка лент на странице /subscribe. */
    public function subscribeForm(): void
    {
        $state = isset($_GET['newsletter']) && is_string($_GET['newsletter']) ? $_GET['newsletter'] : '';
        $allowed = ['sent', 'confirmed', 'unsubscribed', 'invalid', 'wait'];

        echo BaseContainer::instance()->viewFinder()->render('@plugin-newsletter/subscribe-form', [
            'action' => route('plugin.newsletter.subscribe', [], 'post'),
            'state' => in_array($state, $allowed, true) ? $state : '',
        ]);
    }

    /** Отправить следующую пачку писем из очереди (вызывается обслуживанием). */
    public function processQueue(): void
    {
        try {
            $limit = (int) $this->settings()->get('batch_size', 50);
        } catch (\Throwable) {
            $limit = 50;
        }
        $limit = max(10, min(200, $limit));

        try {
            (new NewsletterService())->processQueue($limit, new NewsletterMailer());
        } catch (\Throwable) {
            // Ошибка очереди не должна ломать обслуживание сайта.
        }
    }
}
