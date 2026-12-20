<?php

declare(strict_types=1);

namespace App\Controllers\Content;

use App\Models\Comment;
use App\Models\Post;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Models\Reaction;
use App\Models\PostQuery;
use App\Models\Webmention;
use App\Models\PostAdminQuery;
use App\Models\PostContent;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\CacheTags;
use App\Services\Cache\PageCache;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentPolicy;
use App\Services\Pagination\Paginator;
use App\Services\Comments\CommentService;
use App\Services\Content\AuthorPosts;
use App\Services\Content\PostTypes;
use App\Services\Content\Shortcodes;
use App\Services\EditorJsRenderer;
use App\Controllers\Concerns\FiltersSeo;
use App\Controllers\Concerns\ListingPrivacy;
use App\Controllers\Concerns\Translates;
use App\Services\Feed\FeedVisibility;
use App\Services\Http\AuthorUrl;
use App\Services\Reactions\ActorKey;
use App\Services\Reactions\ReactionSettings;
use App\Services\Seo\ListingSchema;
use App\Services\Profile\ProfileFields;
use App\Services\Seo\ListingSeo;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Публичные листинги: категории, теги, автор, поиск, архив.
 */
final class ListingController extends Controller
{
    use ListingPrivacy;
    use Translates;

    /**
     * Страница со списком всех категорий.
     */
    public function categories(): string
    {
        $categories = Taxonomy::all(Taxonomy::CATEGORY);
        $seo = ListingSeo::categories(count($categories));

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
        $category = Taxonomy::findBySlug(Taxonomy::CATEGORY, $slug);

        if ($category === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (Taxonomy::isFallbackLocale($category)) {
            Redirect::to(\App\Services\Http\Url::term(Taxonomy::CATEGORY, $slug, (string) ($category['locale'] ?? '')), 301);
        }

        $perPage = max(1, (int) $this->container->typedSettings()->get('site.posts_per_page', 10));
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $viewer = FeedVisibility::viewer();
        $condition = FeedVisibility::condition($viewer, FeedVisibility::SCOPE_CATEGORY);

        [$pager, $posts] = Paginator::load(
            $page,
            $perPage,
            static fn (int $limit, int $offset): array
                => Taxonomy::postsPage(Taxonomy::CATEGORY, $slug, $limit, $offset, $condition, (int) $category['id'])
        );

        $posts = PostContent::decorate($posts, $viewer);
        $page = $pager->page();
        $total = $pager->total();
        $this->protectListing($posts, $viewer);

        $seo = ListingSeo::category($category, $total, $page);
        PageCache::addTag(CacheTags::term((int) $category['id']));

        return $this->container->viewFinder()->render('blog/category', [
            'title' => (string) $category['name'],
            'seo' => $seo,
            'listing' => ListingSchema::category($category, $seo, $this->publicPosts($posts), $page),
            'category' => $category,
            'posts' => $posts,
            'pager' => $pager->toArray(),
        ]);
    }

    /**
     * Опубликованные посты по конкретному тегу.
     */
    public function tag(string $slug): string
    {
        $tag = Taxonomy::findBySlug(Taxonomy::TAG, $slug);

        if ($tag === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (Taxonomy::isFallbackLocale($tag)) {
            Redirect::to(\App\Services\Http\Url::term(Taxonomy::TAG, $slug, (string) ($tag['locale'] ?? '')), 301);
        }

        $perPage = max(1, (int) $this->container->typedSettings()->get('site.posts_per_page', 10));
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $viewer = FeedVisibility::viewer();
        $condition = FeedVisibility::condition($viewer, FeedVisibility::SCOPE_TAG);

        [$pager, $posts] = Paginator::load(
            $page,
            $perPage,
            static fn (int $limit, int $offset): array
                => Taxonomy::postsPage(Taxonomy::TAG, $slug, $limit, $offset, $condition, (int) $tag['id'])
        );

        $posts = PostContent::decorate($posts, $viewer);
        $page = $pager->page();
        $total = $pager->total();
        $this->protectListing($posts, $viewer);

        $seo = ListingSeo::tag($tag, $total, $page);
        PageCache::addTag(CacheTags::term((int) $tag['id']));

        return $this->container->viewFinder()->render('blog/tag', [
            'title' => (string) $tag['name'],
            'seo' => $seo,
            'listing' => ListingSchema::tag($tag, $seo, $this->publicPosts($posts), $page),
            'tag' => $tag,
            'posts' => $posts,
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
        $author = UserQuery::findByUsername($username);
        if ($author === null && ctype_digit($username)) {
            $author = UserQuery::findById((int) $username);
        }

        if ($author === null || !User::showAuthorPage($author)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $canonical = AuthorUrl::canonical((string) $author['username']);
        $requestPath = rawurldecode($this->request()->getUri()->getPath());
        $canonicalPath = rawurldecode((string) parse_url($canonical, PHP_URL_PATH));
        if ($requestPath !== $canonicalPath) {
            Redirect::to($canonical . $this->authorRedirectQuery(), 301);
        }

        $perPage = max(1, (int) $this->container->typedSettings()->get('site.posts_per_page', 10));
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $tab = trim((string) $this->request()->get('tab')?->asString());

        $authorId = (int) $author['id'];

        // Число постов и комментариев — для вкладок на странице автора.
        $postsCount = AuthorPosts::count($this->container->hooks(), $author);
        $commentsCount = Comment::countApprovedForUser($authorId);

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
                static fn (int $limit, int $offset): array
                    => [Comment::approvedForUser($authorId, $limit, $offset), $commentsCount]
            );
            $posts = [];
            $total = $commentsCount;
        } else {
            // Пагинатор сам клампит страницу за пределами списка и перезапрашивает
            // строки с корректным offset — раньше этот блок повторялся руками.
            [$pager, $posts] = Paginator::load(
                $page,
                $perPage,
                AuthorPosts::fetch($this->container->hooks(), $author)
            );
            $comments = [];
            $total = $postsCount;
        }

        $viewer = FeedVisibility::viewer();
        $posts = PostContent::decorate($posts, $viewer);
        $page = $pager->page();
        $total = $pager->total();
        $this->protectListing($posts, $viewer);

        $avatarPath = UserQuery::avatarPath($authorId);
        $seo = ListingSeo::author($author, $total, $page);
        PageCache::addTag(CacheTags::author($authorId));

        return $this->container->viewFinder()->render('blog/author', [
            'hide_sidebar' => true,
            'title' => (string) ($author['username'] ?? ''),
            'seo' => $seo,
            'listing' => ListingSchema::author($seo, $this->publicPosts($posts), $author, $page, $avatarPath),
            'author' => $author,
            'author_fields' => ProfileFields::publicFields($authorId),
            'posts' => $posts,
            'comments' => $comments,
            'avatar_path' => $avatarPath,
            'pager' => $pager->toArray(),
            'author_tab' => $tab,
            'posts_count' => $postsCount,
            'comments_count' => $commentsCount,
        ]);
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

        $perPage = max(1, (int) $this->container->typedSettings()->get('site.posts_per_page', 10));
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);

        $results = [];
        $pager = Paginator::forTotal($page, $perPage, 0);

        if ($query !== '') {
            $viewer = FeedVisibility::viewer();
            $condition = FeedVisibility::condition($viewer, FeedVisibility::SCOPE_SEARCH);
            [$pager, $results] = Paginator::load(
                $page,
                $perPage,
                static fn (int $limit, int $offset): array
                    => PostQuery::searchPage($query, $limit, $offset, $condition)
            );
            $results = PostContent::decorate($results, $viewer);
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
        $viewer = FeedVisibility::viewer();
        $condition = FeedVisibility::condition($viewer, FeedVisibility::SCOPE_ARCHIVE);

        if ($year !== null && $month !== null) {
            $posts = PostContent::decorate(PostQuery::byYearMonth($year, $month, $condition), $viewer);
            $this->protectListing($posts, $viewer);
            $seo = ListingSeo::archiveMonth($year, $month, count($posts));

            return $this->container->viewFinder()->render('blog/archive', [
                'title' => $this->t('archive.page_title', [
                    'year' => (string) $year,
                    'month' => \str_pad((string) $month, 2, '0', STR_PAD_LEFT),
                ]),
                'seo' => $seo,
                'listing' => ListingSchema::archiveMonth($seo, $this->publicPosts($posts), $year, $month),
                'posts' => $posts,
                'year' => $year,
                'month' => $month,
                'months' => PostQuery::archiveMonths($condition),
            ]);
        }

        $seo = ListingSeo::archive(PostQuery::countVisible($condition));

        return $this->container->viewFinder()->render('blog/archive', [
            'title' => $this->t('archive.title'),
            'seo' => $seo,
            'listing' => ListingSchema::archive($seo),
            'posts' => [],
            'year' => null,
            'month' => null,
            'months' => PostQuery::archiveMonths($condition),
        ]);
    }
}
