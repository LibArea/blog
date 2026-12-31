<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Taxonomy;
use App\Services\I18n\LocaleResolver;
use App\Services\I18n\Locales;
use App\Services\I18n\TranslatorService;
use App\Controllers\Concerns\ListingPrivacy;
use App\Controllers\Concerns\PaginationInput;
use App\Controllers\Concerns\Translates;
use Hleb\Base\Controller;
use Hleb\Static\Cookies;
use Hleb\Static\Request;
use App\Services\Feed\FeedRegistry;
use App\Services\Feed\FeedVisibility;
use App\Services\Feed\ViewerAwareFeed;
use App\Services\Hooks\Hooks;
use App\Services\Pagination\Paginator;

class HomeController extends Controller
{
    use ListingPrivacy;
    use PaginationInput;
    use Translates;

    /**
     * Главная страница: лента опубликованных записей.
     */
    public function index(): string
    {
        $page = $this->pageNumber();
        $perPage = $this->postsPerPage();
        $viewer = $this->container->feedVisibility()->viewer();

        // Ленту выбирает провайдер; без sort или с неизвестным id — лента
        // по умолчанию (плагин может подменить её хуком feed.default).
        $sort = trim((string) ($this->container->request()->get('sort')?->asString() ?? ''));
        $provider = $this->container->feedRegistry()->get($sort);
        if ($provider instanceof ViewerAwareFeed && !$provider->isAvailableFor($viewer)) {
            $this->container->appRedirect()->to(\App\Services\Http\Url::content('/'));
        }
        if ($provider === null) {
            $default = $this->container->feedRegistry()->default();
            $defaultId = (string) $this->container->hooks()->applyFilters(
                Hooks::FILTER_FEED_DEFAULT,
                $default->id(),
                $viewer
            );
            $provider = $this->container->feedRegistry()->get($defaultId) ?? $default;
        }

        [$pager, $entries] = Paginator::load(
            $page,
            $perPage,
            static fn (int $limit, int $offset): array => $provider->page($limit, $offset)
        );

        $feeds = [];
        foreach ($this->container->feedRegistry()->all() as $id => $feed) {
            if ($feed instanceof ViewerAwareFeed && !$feed->isAvailableFor($viewer)) {
                continue;
            }
            $label = $feed->label();
            $feeds[$id] = preg_match('/^[a-z0-9._-]+$/i', $label) ? $this->t($label) : $label;
        }

        $entries = $this->container->entryContent()->decorate($entries, $viewer);

        // Темам с полными записями в ленте нужен готовый HTML — считаем его
        // один раз здесь, а не в шаблоне. У закрытых записей текста нет.
        $hasCodeBlocks = false;
        foreach ($entries as &$entry) {
            $entry['content_html'] = empty($entry['is_locked']) ? $this->container->entryContent()->contentHtml($entry) : '';
            if (!$hasCodeBlocks
                && $entry['content_html'] !== ''
                && preg_match('/class="[^"]*code-block/', $entry['content_html']) === 1
            ) {
                $hasCodeBlocks = true;
            }
        }
        unset($entry);

        $this->protectListing($entries, $viewer);

        return $this->container->viewFinder()->render('index', [
            'title' => app_name(),
            'posts' => $entries,
            'categories' => $this->container->taxonomy()->all(Taxonomy::CATEGORY),
            'pager' => $pager->toArray(),
            'feeds' => $feeds,
            'active_feed' => $provider->id(),
            'has_code_blocks' => $hasCodeBlocks,
        ]);
    }

    /**
     * Заглушка режима обслуживания (service.maintenance).
     */
    public function maintenance(): string
    {
        return $this->container->viewFinder()->render('maintenance', [
            'hide_sidebar' => true,
            'title' => $this->t('home.maintenance_title'),
        ]);
    }

    /**
     * Переключение языка интерфейса.
     *
     * Устанавливает cookie выбора языка и перенаправляет обратно на ту же
     * страницу (или на главную, если реферер вне текущего хоста).
     */
    public function switchLanguage(string $code): never
    {
        $locale = Locales::canonical($code) ?? LocaleResolver::defaultLocale();

        Cookies::set(
            Locales::cookieName(),
            $locale,
            ['path' => '/', 'httponly' => true, 'samesite' => 'Lax'],
        );

        $userId = LocaleResolver::currentUserId();
        if ($userId !== null) {
            LocaleResolver::saveUserPreference($userId, $locale);
        }

        $base = \App\Services\Http\Url::base();
        $referer = Request::getSingleHeader('Referer')->asString();
        if ($referer !== null && $referer !== '' && str_starts_with($referer, $base)) {
            $this->container->appRedirect()->to($referer);
        }

        $this->container->appRedirect()->to(content_route('homepage'));

        exit;
    }
}
