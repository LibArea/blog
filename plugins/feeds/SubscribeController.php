<?php

declare(strict_types=1);

namespace Plugins\Feeds;

use App\Services\I18n\TranslatorService;
use App\Services\Http\Url;
use App\Services\Plugins\PluginController;
use App\Services\Settings\BlogMode;
use Hleb\Http404NotFoundException;

/**
 * Подписка/отписка от автора.
 *
 * Обычный POST-форма: после обработки редиректит обратно на страницу автора
 * с flash-сообщением. При AJAX-запросе возвращает JSON. Одна и та же форма
 * отправляется в зависимости от того, подписан ли текущий пользователь.
 *
 *   POST /feeds/subscribe/{author_id}     подписаться
 *   POST /feeds/unsubscribe/{author_id}   отписаться
 */
final class SubscribeController extends PluginController
{
    private const FLASH = 'feeds_subscribe';

    protected function pluginSlug(): string
    {
        return 'feeds';
    }

    public function subscribe(): string
    {
        return $this->toggle($this->authorId(), true);
    }

    public function unsubscribe(): string
    {
        return $this->toggle($this->authorId(), false);
    }

    /** ID автора из параметра маршрута. */
    private function authorId(): int
    {
        $authorId = $this->routeParamInt('author_id');
        if ($authorId < 1) {
            throw new Http404NotFoundException(TranslatorService::instance()->t('error.404.title'));
        }

        return $authorId;
    }

    /** Обновить подписку и вернуться на страницу автора. */
    private function toggle(int $authorId, bool $subscribe): string
    {
        $user = $this->currentUser();
        if ($user === null) {
            if ($this->isAjax()) {
                return $this->json(['ok' => false, 'error' => 'auth'], 401);
            }
            $user = $this->requireUser();
        }

        $back = $this->backUrl($authorId);

        if (!BlogMode::isCollective()) {
            if ($this->isAjax()) {
                return $this->json(['ok' => false, 'error' => 'disabled'], 403);
            }
            $this->flash(self::FLASH, 'error.disabled');
            $this->redirect($back);

            return '';
        }

        if (!$this->validCsrf()) {
            if ($this->isAjax()) {
                return $this->json(['ok' => false, 'error' => 'csrf'], 400);
            }
            $this->flash(self::FLASH, 'error.csrf');
            $this->redirect($back);

            return '';
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($authorId === $userId) {
            if ($this->isAjax()) {
                return $this->json(['ok' => false, 'error' => 'self'], 422);
            }
            $this->flash(self::FLASH, 'error.self');
            $this->redirect($back);

            return '';
        }

        $service = new SubscriptionService($this->container->subscription());
        if ($subscribe) {
            $service->subscribe($userId, $authorId);
        } else {
            $service->unsubscribe($userId, $authorId);
        }

        // Страница автора имеет на себе кнопку-состояние — сбросить кэш.
        \App\Services\Cache\PageCache::forgetTags([
            \App\Services\Cache\CacheTags::author($authorId),
        ]);

        $this->flash(self::FLASH, $subscribe ? 'ok.subscribed' : 'ok.unsubscribed');

        if ($this->isAjax()) {
            return $this->json(['ok' => true, 'subscribed' => $subscribe]);
        }

        $this->redirect($back);

        return '';
    }

    /** Куда вернуть после обычной POST-формы: в кабинет или на страницу автора. */
    private function backUrl(int $authorId): string
    {
        $return = trim((string) $this->request()->post('return')->asString());
        if ($return === 'account') {
            return route('account.index');
        }

        $author = $this->container->userQuery()->findById($authorId);

        return $author !== null ? Url::author((string) $author['username']) : Url::content('/');
    }
}
