<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Comment;
use App\Models\Post;
use App\Models\Settings;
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
use App\Services\Cache\PageCache;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentPolicy;
use App\Services\Pagination\Paginator;
use App\Services\Comments\CommentService;
use App\Services\Content\PostTypes;
use App\Services\Content\Shortcodes;
use App\Services\EditorJsRenderer;
use App\Controllers\Concerns\FiltersSeo;
use App\Controllers\Concerns\Translates;
use App\Services\Reactions\ActorKey;
use App\Services\Reactions\ReactionSettings;
use App\Services\Security\Csrf;
use App\Services\Seo\ListingSchema;
use App\Services\Seo\ListingSeo;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Публичная часть блога: один пост, поиск, архив, категории, теги.
 */
final class BlogController extends Controller
{
    use FiltersSeo;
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

        $perPage = max(1, (int) Settings::get('site.posts_per_page', 10));
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);

        [$pager, $posts] = Paginator::load(
            $page,
            $perPage,
            static fn (int $limit, int $offset): array => Taxonomy::postsPage(Taxonomy::CATEGORY, $slug, $limit, $offset)
        );

        $posts = PostContent::decorate($posts);
        $page = $pager->page();
        $total = $pager->total();

        $seo = ListingSeo::category($category, $total, $page);

        return $this->container->viewFinder()->render('blog/category', [
            'title' => (string) $category['name'],
            'seo' => $seo,
            'listing' => ListingSchema::category($category, $seo, $posts, $page),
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

        $perPage = max(1, (int) Settings::get('site.posts_per_page', 10));
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);

        [$pager, $posts] = Paginator::load(
            $page,
            $perPage,
            static fn (int $limit, int $offset): array => Taxonomy::postsPage(Taxonomy::TAG, $slug, $limit, $offset)
        );

        $posts = PostContent::decorate($posts);
        $page = $pager->page();
        $total = $pager->total();

        $seo = ListingSeo::tag($tag, $total, $page);

        return $this->container->viewFinder()->render('blog/tag', [
            'title' => (string) $tag['name'],
            'seo' => $seo,
            'listing' => ListingSchema::tag($tag, $seo, $posts, $page),
            'tag' => $tag,
            'posts' => $posts,
            'pager' => $pager->toArray(),
        ]);
    }

    /**
     * Запись по адресу /{slug}.
     *
     * Тип выбирается по реестру: перебираем типы с этим маршрутом в порядке
     * приоритета, а не «если не пост — значит страница». Новый тип с корневым
     * адресом подключится сам, без правки этого метода.
     */
    public function post(string $slug): string
    {
        foreach (PostTypes::routable() as $type => $config) {
            if (($config['route'] ?? '') !== '/{slug}') {
                continue;
            }

            $post = PostQuery::findPublishedByType($type, $slug);
            if ($post === null) {
                continue;
            }

            return $type === 'page' ? $this->renderPage($post) : $this->renderPost($post);
        }

        throw new Http404NotFoundException($this->t('error.404.title'));
    }

    /**
     * Страница записи: комментарии, реакции, похожие, метаданные.
     *
     * @param array<string, mixed> $post
     */
    private function renderPost(array $post): string
    {
        $post = PostContent::decorate([$post])[0];

        $hooks = $this->container->hooks();
        $content = (new Shortcodes($hooks))->expand(
            (string) $hooks->applyFilters('post.content', PostContent::contentHtml($post), $post),
            $post
        );
        $postTitle = (string) $hooks->applyFilters('post.title', (string) $post['title'], $post);

        $rawContent = (string) ($post['content_json'] ?? '');
        $renderer = new EditorJsRenderer();

        $approved = Comment::approvedForPost((int) $post['id']);
        $commentsMode = Settings::value('comments.mode') === 'flat' ? 'flat' : 'threaded';
        $authService = new AuthService();
        $canReply = $authService->check();
        $viewerId = $authService->id();

        // Режим реакций у постов и комментариев настраивается отдельно.
        $reactionMode = ReactionSettings::mode('post');
        $reactionKinds = ReactionSettings::kinds('post');
        $reactionsEnabled = $reactionMode !== ReactionSettings::OFF;
        $commentReactionKinds = ReactionSettings::kinds('comment');
        $reactionCounts = [];
        $reactionActor = null;

        if ($reactionsEnabled) {
            $reactionCounts = Reaction::countsForTarget('post', (int) $post['id']);
            $reactionActor = Reaction::actorKind('post', (int) $post['id'], ActorKey::forVisitor($viewerId));
        }

        // Права считает сервер: тема только показывает кнопки.
        $viewer = $authService->check() ? $authService->user() : null;
        $policy = new CommentPolicy($viewer);
        foreach ($approved as &$commentRow) {
            $commentRow['can_edit'] = $policy->canEdit($commentRow);
            $commentRow['can_delete'] = $policy->canDelete($commentRow)
                && !$policy->authorDeleteBlockedByReplies($commentRow, $approved);
            $commentRow['can_moderate'] = $policy->canModerate();
            $commentRow['is_author'] = $policy->isAuthor($commentRow);
        }
        unset($commentRow);

        $commentsReactions = ReactionSettings::enabled('comment');
        if ($commentsReactions && $approved !== []) {
            $commentIds = array_map(static fn (array $c): int => (int) $c['id'], $approved);
            $counts = Reaction::countsForTargets('comment', $commentIds);
            $mine = Reaction::actorKindsFor('comment', $commentIds, ActorKey::forVisitor($viewerId));
            foreach ($approved as &$c) {
                $c['reaction_counts'] = $counts[(int) $c['id']] ?? [];
                $c['reaction_actor'] = $mine[(int) $c['id']] ?? null;
            }
            unset($c);
        }

return $this->container->viewFinder()->render(PostTypes::template('post') ?? 'blog/post', [
            'title' => (string) ($post['seo_title'] ?: $postTitle),
            'seo' => [
                'title' => (string) ($post['seo_title'] ?: $postTitle),
                'description' => $this->seoDescription((string) ($post['seo_description'] ?: $post['excerpt']), [
                    'type' => 'post',
                    'post' => $post,
                ]),
                // Обложка или первая картинка текста — чтобы превью в соцсетях было у записи.
                'image' => (string) (($post['cover_path'] ?? '') !== '' ? $post['cover_path'] : (\App\Models\PostContent::firstContentImage($post['content_json'] ?? null) ?? '')),
                // Снятая галочка «в sitemap» убирает запись и из индекса.
                'robots' => (int) ($post['in_sitemap'] ?? 1) === 1 ? null : 'noindex, follow',
            ],
            'post' => $post,
            'post_title' => $postTitle,
            'content_html' => $content,
            'toc' => $renderer->headings($rawContent),
            'related' => PostContent::decorate(PostQuery::related((int) $post['id'], 3)),
            'tags' => Taxonomy::forPost((int) $post['id']),
            'mentions' => \App\Models\Settings::flag('webmention.enabled') ? Webmention::approvedForPost((int) $post['id']) : [],
            'comments' => $commentsMode === 'flat' ? $approved : Comment::tree($approved),
            'comments_flat' => $commentsMode === 'flat',
            'comments_can_reply' => $canReply,
            'comments_max_depth' => Settings::number('comments.max_depth', 1, 5),
            'comments_count' => count($approved),
            'comments_enabled' => Settings::flag('comments.enabled'),
            'comments_closed' => (int) ($post['comments_closed'] ?? 0) === 1,
            'comments_guests' => Settings::flag('comments.guests_allowed'),
            'comments_moderation' => Settings::flag('comments.moderation'),
            'reactions_enabled' => $reactionsEnabled,
            'reaction_mode' => $reactionMode,
            'reaction_kinds' => $reactionKinds,
            'comment_reaction_kinds' => $commentReactionKinds,
            'reaction_counts' => $reactionCounts,
            'reaction_actor' => $reactionActor,
            'comments_reactions' => $commentsReactions,
        ]);
    }

    /**
     * Публичная страница типа `page`, найденная резолвером адреса.
     *
     * @param array<string, mixed> $page
     */
    private function renderPage(array $page): string
    {

        return $this->container->viewFinder()->render(PostTypes::template('page') ?? 'blog/page', [
            'title' => (string) $page['title'],
            'seo' => [
                'title' => (string) (($page['seo_title'] ?? '') !== '' ? $page['seo_title'] : $page['title']),
                'description' => $this->seoDescription((string) ($page['seo_description'] ?? ''), [
                    'type' => 'page',
                    'page' => $page,
                ]),
                // Снятая галочка «в sitemap» убирает страницу и из индекса.
                'robots' => (int) ($page['in_sitemap'] ?? 1) === 1 ? null : 'noindex, follow',
            ],
            'page' => $page,
            'content_html' => (new Shortcodes($this->container->hooks()))->expand(
                PostContent::contentHtml($page),
                $page
            ),
        ]);
    }
    /**
     * Превью черновика по секретной ссылке: /preview/{id}/{token}.
     *
     * Ссылку можно отправить на вычитку до публикации. Токен производный
     * от ключа сайта, поэтому постоянный и не требует полей в базе.
     */
    public function preview(int $id, string $token): string
    {
        $post = PostAdminQuery::findForEdit($id);

        if ($post === null || !hash_equals(Post::previewToken($id), $token)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        // Черновик не должен попадать ни в кэш, ни в поиск.
        PageCache::disable();
        $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->response()->setHeader('Cache-Control', 'no-store');

        $post = PostContent::decorate([$post])[0];
        $rawContent = (string) ($post['content_json'] ?? '');
        $renderer = new EditorJsRenderer();

        return $this->container->viewFinder()->render(PostTypes::template('post') ?? 'blog/post', [
            'title' => $this->t('post.preview_title'),
            'seo' => [
                'title' => $this->t('post.preview_title'),
                'description' => $this->seoDescription('', ['type' => 'post', 'post' => $post]),
            ],
            'post' => $post,
            'post_title' => (string) $post['title'],
            'content_html' => $renderer->render($rawContent),
            'toc' => $renderer->headings($rawContent),
            'related' => [],
            'tags' => Taxonomy::forPost((int) $post['id']),
            'preview_mode' => true,
            'comments' => [],
            'comments_flat' => false,
            'comments_can_reply' => false,
            'comments_max_depth' => 1,
            'comments_count' => 0,
            'comments_enabled' => false,
            'comments_guests' => false,
            'comments_moderation' => false,
            'mentions' => [],
        ]);
    }

    /**
     * Отправка комментария (POST).
     *
     * Гостям — имя/email, авторизованным — из учётной записи. Новый комментарий
     * уходит на модерацию (status=pending).
     */
    public function storeComment(): void
    {
        $result = (new CommentService(
            $this->request(),
            $this->container->hooks(),
            fn (string $key, array $params = []): string => $this->t($key, $params)
        ))->submit();

        $back = '/' . ltrim($result['slug'], '/') . '#comments';

        if ($result['status'] === 'error') {
            Session::setFlash('comment_error', (string) $result['error']);
            Redirect::to($back);
        }

        if ($result['status'] === 'ok') {
            Session::setFlash(
                'comment_success',
                $this->t($result['moderation'] ? 'comment.done_pending' : 'comment.done_published')
            );

            $this->invalidateAfterComment((string) $result['slug']);
        }

        Redirect::to($back);
    }

    /**
     * Комментарий меняет страницу поста, счётчики на главной, в архиве
     * и на страницах его категорий и тегов — пересчитывать их будем заново.
     */
    private function invalidateAfterComment(string $slug): void
    {
        $slug = ltrim($slug, '/');
        $post = $slug !== '' ? PostQuery::findBySlug($slug) : null;

        $terms = $post !== null ? Taxonomy::forPostAllTypes((int) $post['id']) : [];

        PageCache::forget(CacheInvalidator::forComment($slug, $terms));
    }

    /** Изменить комментарий автором или модератором (POST). */
    public function updateComment(int $id): void
    {
        $this->applyCommentAction($id, 'edit');
    }

    /** Мягко удалить комментарий автором или модератором (POST). */
    public function deleteComment(int $id): void
    {
        $this->applyCommentAction($id, 'delete');
    }

    /**
     * Общая обработка правки и удаления: проверка CSRF, прав из CommentPolicy,
     * затем возврат к комментарию на странице записи.
     */
    private function applyCommentAction(int $id, string $action): void
    {
        $auth = new AuthService();
        $viewer = $auth->check() ? $auth->user() : null;

        if ($viewer === null) {
            Redirect::to('/login');

            return;
        }

        $comment = Comment::find($id);
        if ($comment === null || !empty($comment['deleted_at'])) {
            Session::setFlash('comment_error', $this->t('comment.edit_not_found'));
            Redirect::to('/');

            return;
        }

        $back = $this->commentBackUrl($comment);

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('comment_error', $this->t('error.session_expired'));
            Redirect::to($back);
            return;
        }

        $actions = new CommentActions(new CommentPolicy($viewer));

        if ($action === 'delete') {
            $result = $actions->delete($comment);
        } else {
            $result = $actions->edit(
                $comment,
                (string) $this->request()->post('content')->asString(),
                Settings::number('comments.min_length', 1, 500)
            );
        }

        if ($result['status'] === 'error') {
            Session::setFlash('comment_error', $this->t((string) ($result['error'] ?? 'error.action_failed')));
            Redirect::to($back);
        }

        Session::setFlash(
            'comment_success',
            $this->t($action === 'delete' ? 'comment.delete_ok' : 'comment.edit_ok')
        );
        Redirect::to($back);
    }

    /**
     * Ссылка на комментарий: страница записи плюс якорь.
     *
     * @param array<string, mixed> $comment
     */
    private function commentBackUrl(array $comment): string
    {
        $post = PostQuery::findPublishedById((int) ($comment['post_id'] ?? 0));
        $slug = is_array($post) ? (string) ($post['slug'] ?? '') : '';

        return ($slug !== '' ? '/' . ltrim($slug, '/') : '/') . '#comment-' . (int) ($comment['id'] ?? 0);
    }

/**
     * Публичная страница автора: /author/{username}.
     *
     * Показывает опубликованные посты автора. Если автор скрыл страницу
     * (show_author_page = 0) или её нет — 404.
     */
    public function author(string $username): string
    {
        $author = UserQuery::findByUsername($username);

        if ($author === null || !User::showAuthorPage($author)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $perPage = max(1, (int) Settings::get('site.posts_per_page', 10));
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);

        // Пагинатор сам клампит страницу за пределами списка и перезапрашивает
        // строки с корректным offset — раньше этот блок повторялся руками.
        [$pager, $posts] = Paginator::load(
            $page,
            $perPage,
            static fn (int $limit, int $offset): array => PostQuery::latestByAuthorPage((int) $author['id'], $limit, $offset)
        );

        $posts = PostContent::decorate($posts);
        $page = $pager->page();
        $total = $pager->total();

        $avatarPath = UserQuery::avatarPath((int) $author['id']);
        $seo = ListingSeo::author($author, $total, $page);

        return $this->container->viewFinder()->render('blog/author', [
            'hide_sidebar' => true,
            'title' => (string) ($author['username'] ?? ''),
            'seo' => $seo,
            'listing' => ListingSchema::author($seo, $posts, $author, $page, $avatarPath),
            'author' => $author,
            'posts' => $posts,
            'avatar_path' => $avatarPath,
            'pager' => $pager->toArray(),
        ]);
    }

    /**
     * Поиск: страница поиска.
     */
    public function search(): string
    {
        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));

        $perPage = max(1, (int) Settings::get('site.posts_per_page', 10));
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);

        $results = [];
        $pager = Paginator::forTotal($page, $perPage, 0);

        if ($query !== '') {
            [$pager, $results] = Paginator::load(
                $page,
                $perPage,
                static fn (int $limit, int $offset): array => PostQuery::searchPage($query, $limit, $offset)
            );
            $results = PostContent::decorate($results);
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
        if ($year !== null && $month !== null) {
            $posts = PostContent::decorate(PostQuery::byYearMonth($year, $month));
            $seo = ListingSeo::archiveMonth($year, $month, count($posts));

            return $this->container->viewFinder()->render('blog/archive', [
                'title' => $this->t('archive.page_title', [
                    'year' => (string) $year,
                    'month' => \str_pad((string) $month, 2, '0', STR_PAD_LEFT),
                ]),
                'seo' => $seo,
                'listing' => ListingSchema::archiveMonth($seo, $posts, $year, $month),
                'posts' => $posts,
                'year' => $year,
                'month' => $month,
                'months' => PostQuery::archiveMonths(),
            ]);
        }

        $seo = ListingSeo::archive(PostQuery::countPublished());

        return $this->container->viewFinder()->render('blog/archive', [
            'title' => $this->t('archive.title'),
            'seo' => $seo,
            'listing' => ListingSchema::archive($seo),
            'posts' => [],
            'year' => null,
            'month' => null,
            'months' => PostQuery::archiveMonths(),
        ]);
    }
}
