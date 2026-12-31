<?php

declare(strict_types=1);

namespace App\Controllers\Content;

use App\Models\Taxonomy;
use App\Models\Subscription;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\CacheTags;
use App\Services\Cache\PageCache;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentPolicy;
use App\Services\Pagination\Paginator;
use App\Services\Comments\CommentService;
use App\Services\Content\EntryTypes;
use App\Services\Content\Shortcodes;
use App\Services\EditorJsRenderer;
use App\Controllers\Concerns\FiltersSeo;
use App\Controllers\Concerns\ListingPrivacy;
use App\Controllers\Concerns\PaginationInput;
use App\Controllers\Concerns\Translates;
use App\Services\Feed\FeedVisibility;
use App\Services\Http\AuthorUrl;
use App\Services\Payments\DonationSettings;
use App\Services\Reactions\ActorKey;
use App\Services\Reactions\ReactionSettings;
use App\Services\Seo\ListingSchema;
use App\Services\Profile\DonationUrl;
use App\Services\Profile\ProfileFields;
use App\Services\Settings\BlogMode;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Публичные листинги: категории, теги, автор, поиск, архив.
 */
final class ListingController extends Controller
{
    use ListingPrivacy;
    use PaginationInput;
    use Translates;

    /**
     * Страница со списком всех категорий.
     */
    public function categories(): string
    {
        $categories = $this->container->taxonomy()->all(Taxonomy::CATEGORY);
        $seo = $this->container->listingSeo()->categories(count($categories));

        return $this->container->viewFinder()->render('blog/categories', [
            'title' => $this->t('categories.title'),
            'seo' => $seo,
            'listing' => ListingSchema::categories($seo, $categories),
            'categories' => $categories,
        ]);
    }

    /**
     * Опубликованные посты конкретной категории.
     */
    public function category(string $slug): string
    {
        return $this->termListing(Taxonomy::CATEGORY, $slug);
    }

    /**
     * Опубликованные посты по конкретному тегу.
     */
    public function tag(string $slug): string
    {
        return $this->termListing(Taxonomy::TAG, $slug);
    }

    /**
     * Страница термина таксономии: категория и тег отличаются только типом,
     * областью видимости ленты, SEO-схемой и шаблоном.
     */
    private function termListing(string $taxonomy, string $slug): string
    {
        $term = $this->container->taxonomy()->findBySlug($taxonomy, $slug);

        if ($term === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (Taxonomy::isFallbackLocale($term)) {
            $this->container->appRedirect()->to(\App\Services\Http\Url::term($taxonomy, $slug, (string) ($term['locale'] ?? '')), 301);
        }

        $isCategory = $taxonomy === Taxonomy::CATEGORY;
        $perPage = $this->postsPerPage();
        $page = $this->pageNumber();
        $viewer = $this->container->feedVisibility()->viewer();
        $condition = $this->container->feedVisibility()->condition(
            $viewer,
            $isCategory ? FeedVisibility::SCOPE_CATEGORY : FeedVisibility::SCOPE_TAG
        );

        [$pager, $entries] = Paginator::load(
            $page,
            $perPage,
            fn (int $limit, int $offset): array
                => $this->container->taxonomy()->postsPage($taxonomy, $slug, $limit, $offset, $condition, (int) $term['id'])
        );

        $entries = $this->container->entryContent()->decorate($entries, $viewer);
        $page = $pager->page();
        $total = $pager->total();
        $this->protectListing($entries, $viewer);

        $seo = $isCategory
            ? $this->container->listingSeo()->category($term, $total, $page)
            : $this->container->listingSeo()->tag($term, $total, $page);
        PageCache::addTag(CacheTags::term((int) $term['id']));

        $listing = $isCategory
            ? ListingSchema::category($term, $seo, $this->publicPosts($entries), $page)
            : ListingSchema::tag($term, $seo, $this->publicPosts($entries), $page);
        $termKey = $isCategory ? 'category' : 'tag';
        $template = $isCategory ? 'blog/category' : 'blog/tag';

        return $this->container->viewFinder()->render($template, [
            'title' => (string) $term['name'],
            'seo' => $seo,
            'listing' => $listing,
            $termKey => $term,
            'posts' => $entries,
            'pager' => $pager->toArray(),
        ]);
    }

    /**
         * Публичная страница автора: канонический адрес по никнейму
         * (/author/{username} или /@{username} по настройке).
         *
         * Старый адрес с ID и альтернативный формат отвечают 301 на канонический.
         * Если автор скрыл страницу (show_author_page = 0) или её нет — 404.
         */
    public function author(string $username): string
    {
        $author = $this->container->userQuery()->findByUsername($username);
        if ($author === null && ctype_digit($username)) {
            $author = $this->container->userQuery()->findById((int) $username);
        }

        if ($author === null || !$this->container->user()->showAuthorPage($author)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $canonical = AuthorUrl::canonical((string) $author['username']);
        $requestPath = rawurldecode($this->request()->getUri()->getPath());
        $canonicalPath = rawurldecode((string) parse_url($canonical, PHP_URL_PATH));
        if ($requestPath !== $canonicalPath) {
            $this->container->appRedirect()->to($canonical . $this->authorRedirectQuery(), 301);
        }

        $perPage = $this->postsPerPage();
        $page = $this->pageNumber();
        $tab = trim((string) $this->request()->get('tab')?->asString());

        $authorId = (int) $author['id'];

        // Число постов и комментариев — для вкладок на странице автора.
        $postsCount = $this->container->authorEntries()->count($this->container->hooks(), $author);
        $commentsCount = $this->container->comment()->countApprovedForUser($authorId);

        // Вкладки в шаблоне показываются только непустые, поэтому и открывать
        // пустую незачем: переход на неё означает соседнюю. Если пусто везде,
        // остаемся на «posts» — шаблон покажет единственное пустое сообщение.
        $hasPosts = $postsCount > 0;
        $hasComments = $commentsCount > 0;

        if ($tab !== 'posts' && $tab !== 'comments') {
            $tab = $hasPosts ? 'posts' : 'comments';
        }
        if ($tab === 'posts' && !$hasPosts) {
            $tab = 'comments';
        }
        if ($tab === 'comments' && !$hasComments) {
            $tab = 'posts';
        }

        if ($tab === 'comments') {
            [$pager, $comments] = Paginator::load(
                $page,
                $perPage,
                fn (int $limit, int $offset): array
                    => [$this->container->comment()->approvedForUser($authorId, $limit, $offset), $commentsCount]
            );
            $entries = [];
            $total = $commentsCount;
        } else {
            // Пагинатор сам клампит страницу за пределами списка и перезапрашивает
            // строки с корректным offset — раньше этот блок повторялся руками.
            [$pager, $entries] = Paginator::load(
                $page,
                $perPage,
                $this->container->authorEntries()->fetch($this->container->hooks(), $author)
            );
            $comments = [];
            $total = $postsCount;
        }

        $viewer = $this->container->feedVisibility()->viewer();
        $entries = $this->container->entryContent()->decorate($entries, $viewer);
        $page = $pager->page();
        $total = $pager->total();
        $this->protectListing($entries, $viewer);

        $avatarPath = $this->container->userQuery()->avatarPath($authorId);
        $seo = $this->container->listingSeo()->author($author, $total, $page);
        $isCollective = BlogMode::isCollective();
        $donateMode = DonationSettings::mode();
        $authorDonateUrl = $isCollective
            && $donateMode === DonationSettings::AUTHOR
            ? DonationUrl::display((string) ($author['donate_url'] ?? ''))
            : '';
        $viewerId = $this->container->auth()->id();
        $authorSubscribed = $viewerId !== null && $viewerId > 0
            && isset($this->container->subscription()->subscribedTargets(
                $viewerId,
                Subscription::AUTHOR,
                [$authorId]
            )[$authorId]);
        PageCache::addTag(CacheTags::author($authorId));

        return $this->container->viewFinder()->render('blog/author', [
            'hide_sidebar' => true,
            'title' => (string) ($author['username'] ?? ''),
            'seo' => $seo,
            'listing' => ListingSchema::author($seo, $this->publicPosts($entries), $author, $page, $avatarPath),
            'author' => $author,
            'author_fields' => $this->container->profileFields()->publicFields($authorId),
            'is_collective' => $isCollective,
            'author_donate_url' => $authorDonateUrl,
            'author_subscribed' => $authorSubscribed,
            'author_is_self' => $viewerId !== null && $viewerId === $authorId,
            'donate_mode' => $donateMode,
            'posts' => $entries,
            'comments' => $comments,
            'avatar_path' => $avatarPath,
            'pager' => $pager->toArray(),
            'author_tab' => $tab,
            'posts_count' => $postsCount,
            'comments_count' => $commentsCount,
        ]);
    }

    /** Подписаться на автора или отписаться (POST). */
    public function toggleAuthorSubscription(string $username): void
    {
        $auth = $this->container->auth();
        $user = $auth->check() ? $auth->user() : null;

        if ($user === null) {
            $this->container->appRedirect()->to(route('login'));

            return;
        }

        $author = $this->container->userQuery()->findByUsername($username);
        if ($author === null || !$this->container->user()->isActive($author)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $userId = (int) ($user['id'] ?? 0);
        $authorId = (int) ($author['id'] ?? 0);
        if ($userId !== $authorId) {
            $subscribed = $this->container->subscription()->toggle($userId, Subscription::AUTHOR, $authorId);
            PageCache::forgetTags([CacheTags::author($authorId)]);
            $this->container->appSession()->setFlash(
                'author_subscription',
                $this->t($subscribed ? 'author.subscribe_ok' : 'author.unsubscribe_ok')
            );
        }

        $back = trim((string) $this->request()->post('back')->asString());
        if ($back === '' || $back[0] !== '/' || str_starts_with($back, '//') || str_contains($back, '\\')) {
            $back = route('author.show', ['username' => (string) $author['username']]);
        }

        $this->container->appRedirect()->to($back);
    }

    /** Сохранить вкладку и страницу при 301-редиректе на канонический адрес автора. */
    private function authorRedirectQuery(): string
    {
        $query = [];
        $tab = trim((string) ($this->request()->get('tab')?->asString() ?? ''));
        if ($tab === 'posts' || $tab === 'comments') {
            $query['tab'] = $tab;
        }
        $page = (int) ($this->request()->get('page')?->asPositiveInt() ?? 0);
        if ($page > 1) {
            $query['page'] = $page;
        }

        return $query === [] ? '' : '?' . http_build_query($query);
    }

    /**
     * Поиск: страница поиска.
     */
    public function search(): string
    {
        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));

        $perPage = $this->postsPerPage();
        $page = $this->pageNumber();

        $results = [];
        $pager = Paginator::forTotal($page, $perPage, 0);

        if ($query !== '') {
            $viewer = $this->container->feedVisibility()->viewer();
            $condition = $this->container->feedVisibility()->condition($viewer, FeedVisibility::SCOPE_SEARCH);
            [$pager, $results] = Paginator::load(
                $page,
                $perPage,
                fn (int $limit, int $offset): array
                    => $this->container->entryQuery()->searchPage($query, $limit, $offset, $condition)
            );
            $results = $this->container->entryContent()->decorate($results, $viewer);
            $this->protectListing($results, $viewer);
        }

        return $this->container->viewFinder()->render('blog/search', [
            'title' => $this->t('search.title'),
            'query' => $query,
            'results' => $results,
            'pager' => $pager->toArray(),
        ]);
    }

    /**
     * Архив: список месяцев или посты за выбранный месяц.
     */
    public function archive(?int $year = null, ?int $month = null): string
    {
        $viewer = $this->container->feedVisibility()->viewer();
        $condition = $this->container->feedVisibility()->condition($viewer, FeedVisibility::SCOPE_ARCHIVE);

        if ($year !== null && $month !== null) {
            $entries = $this->container->entryContent()->decorate($this->container->entryQuery()->byYearMonth($year, $month, $condition), $viewer);
            $this->protectListing($entries, $viewer);
            $seo = $this->container->listingSeo()->archiveMonth($year, $month, count($entries));

            return $this->container->viewFinder()->render('blog/archive', [
                'title' => $this->t('archive.page_title', [
                    'year' => (string) $year,
                    'month' => \str_pad((string) $month, 2, '0', STR_PAD_LEFT),
                ]),
                'seo' => $seo,
                'listing' => ListingSchema::archiveMonth($seo, $this->publicPosts($entries), $year, $month),
                'posts' => $entries,
                'year' => $year,
                'month' => $month,
                'months' => $this->container->entryQuery()->archiveMonths($condition),
            ]);
        }

        $seo = $this->container->listingSeo()->archive($this->container->entryQuery()->countVisible($condition));

        return $this->container->viewFinder()->render('blog/archive', [
            'title' => $this->t('archive.title'),
            'seo' => $seo,
            'listing' => ListingSchema::archive($seo),
            'posts' => [],
            'year' => null,
            'month' => null,
            'months' => $this->container->entryQuery()->archiveMonths($condition),
        ]);
    }
}
