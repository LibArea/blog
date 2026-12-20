<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Taxonomy;
use App\Services\I18n\LocaleResolver;
use App\Services\I18n\Locales;
use App\Services\I18n\TranslatorService;
use App\Controllers\Concerns\ListingPrivacy;
use App\Controllers\Concerns\Translates;
use Hleb\Base\Controller;
use Hleb\Static\Cookies;
use Hleb\Static\Redirect;
use Hleb\Static\Request;
use App\Models\PostQuery;
use App\Models\PostContent;
use App\Services\Feed\FeedRegistry;
use App\Services\Feed\FeedVisibility;
use App\Services\Feed\ViewerAwareFeed;
use App\Services\Hooks\Hooks;
use App\Services\Pagination\Paginator;

class HomeController extends Controller
{
    use ListingPrivacy;
    use Translates;

    /**
     * Главная страница: лента опубликованных записей.
     */
    public function index(): string
    {
        $page = max(1, $this->container->request()->get('page')?->asPositiveInt() ?? 1);
        $perPage = max(1, (int) $this->container->typedSettings()->get('site.posts_per_page', 10));
        $viewer = FeedVisibility::viewer();

        // Ленту выбирает провайдер; без sort или с неизвестным id — лента
        // по умолчанию (плагин может подменить её хуком feed.default).
        $sort = trim((string) ($this->container->request()->get('sort')?->asString() ?? ''));
        $provider = FeedRegistry::get($sort);
        if ($provider instanceof ViewerAwareFeed && !$provider->isAvailableFor($viewer)) {
            Redirect::to(\App\Services\Http\Url::content('/'));
        }
        if ($provider === null) {
            $default = FeedRegistry::default();
            $defaultId = (string) $this->container->hooks()->applyFilters(
                Hooks::FILTER_FEED_DEFAULT,
                $default->id(),
                $viewer
            );
            $provider = FeedRegistry::get($defaultId) ?? $default;
        }

        [$pager, $posts] = Paginator::load(
            $page,
            $perPage,
            static fn (int $limit, int $offset): array => $provider->page($limit, $offset)
        );

        $feeds = [];
        foreach (FeedRegistry::all() as $id => $feed) {
            if ($feed instanceof ViewerAwareFeed && !$feed->isAvailableFor($viewer)) {
                continue;
            }
            $label = $feed->label();
            $feeds[$id] = preg_match('/^[a-z0-9._-]+$/i', $label) ? $this->t($label) : $label;
        }

        $posts = PostContent::decorate($posts, $viewer);

        // Темам с полными записями в ленте нужен готовый HTML — считаем его
        // один раз здесь, а не в шаблоне. У закрытых записей текста нет.
        foreach ($posts as &$post) {
            $post['content_html'] = empty($post['is_locked']) ? PostContent::contentHtml($post) : '';
        }
        unset($post);

        $this->protectListing($posts, $viewer);

        return $this->container->viewFinder()->render('index', [
            'title' => app_name(),
            'posts' => $posts,
            'categories' => Taxonomy::all(Taxonomy::CATEGORY),
            'pager' => $pager->toArray(),
            'feeds' => $feeds,
            'active_feed' => $provider->id(),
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
            Redirect::to($referer);
        }

        Redirect::to(content_route('homepage'));

        exit;
    }
}
