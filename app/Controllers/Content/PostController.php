<?php

declare(strict_types=1);

namespace App\Controllers\Content;

use App\Services\Hooks\Hooks;
use App\Models\Comment;
use App\Models\Post;
use App\Models\Settings;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Models\Reaction;
use App\Models\PostQuery;
use App\Models\PostSlug;
use App\Models\Subscription;
use App\Models\Webmention;
use App\Models\PostAdminQuery;
use App\Models\PostContent;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentOrder;
use App\Services\Comments\CommentPolicy;
use App\Services\Pagination\Paginator;
use App\Services\Comments\CommentService;
use App\Services\Content\PostTypes;
use App\Services\Content\PostAccess;
use App\Services\Content\Shortcodes;
use App\Services\I18n\LocaleFormatter;
use App\Services\Payments\PaymentGateways;
use App\Services\Security\Csrf;
use App\Services\Session\FrontSession;
use App\Services\EditorJsRenderer;
use App\Controllers\Concerns\FiltersSeo;
use App\Controllers\Concerns\Translates;
use App\Services\Reactions\ActorKey;
use App\Services\Reactions\ReactionSettings;
use App\Services\Seo\ListingSchema;
use App\Services\Seo\ListingSeo;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Публичная запись: страница типа с корневым адресом, страница-страница и превью черновика.
 */
final class PostController extends Controller
{
    use FiltersSeo;
    use Translates;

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

            $post = PostQuery::findPublishedAnyVisibility($type, $slug);
            if ($post === null) {
                continue;
            }

            $viewer = $this->viewer();
            if (PostAccess::needsPassword($post) && !PostAccess::canSeePage($post, $viewer)) {
                return $this->passwordForm($post);
            }
            if (!PostAccess::canSeePage($post, $viewer)) {
                throw new Http404NotFoundException($this->t('error.404.title'));
            }
            if (PostAccess::requiresPurchase($post) && !PostAccess::canView($post, $viewer)) {
                return $this->renderPaidPost($post, $viewer);
            }

            return $type === 'page' ? $this->renderPage($post) : $this->renderPost($post);
        }

        // Прежний адрес записи после смены slug: 301 на текущий адрес.
        $moved = PostSlug::target($slug);
        if ($moved !== null) {
            $route = (string) (PostTypes::routable()[$moved['type']]['route'] ?? '');
            if ($route === '/{slug}') {
                Redirect::to(PostTypes::url($moved['type'], $moved['slug']), 301);
            }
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
        $this->applyVisibilityHeaders($post);

        // Учёт просмотров: отметка для кэша и инкремент для текущей выдачи.
        // При отдаче из кэша просмотр засчитывается в ControllerEvent::before().
        $postId = (int) $post['id'];
        PageCache::setPost($postId);
        if (\App\Services\Analytics\PostViews::record($postId)) {
            $post['views'] = (int) ($post['views'] ?? 0) + 1;
        }

        $post = PostContent::decorate([$post])[0];

        $hooks = $this->container->hooks();
        $content = (new Shortcodes($hooks))->expand(
            (string) $hooks->applyFilters(Hooks::FILTER_POST_CONTENT, PostContent::contentHtml($post), $post),
            $post
        );
        $postTitle = (string) $hooks->applyFilters(Hooks::FILTER_POST_TITLE, (string) $post['title'], $post);

        $rawContent = (string) ($post['content_json'] ?? '');
        $renderer = new EditorJsRenderer();

        $approved = Comment::approvedForPost((int) $post['id']);
        $commentsMode = Settings::value('comments.mode') === 'flat' ? 'flat' : 'threaded';
        $commentsSort = CommentOrder::normalize((string) ($this->request()->get('comments')?->asString() ?? ''));
        $authService = new AuthService();
        $commentsEnabled = Settings::flag('comments.enabled');
        $commentsClosed = (int) ($post['comments_closed'] ?? 0) === 1;
        $commentsGuests = Settings::flag('comments.guests_allowed');
        $canReply = $authService->check() && $commentsEnabled && !$commentsClosed;
        $viewerId = $authService->id();

        $rootIds = Comment::rootIdsFor($approved);
        $subscribedRoots = [];
        if ($commentsMode !== 'flat' && $viewerId !== null && $approved !== []) {
            $subscribedRoots = Subscription::subscribedTargets(
                $viewerId,
                Subscription::COMMENT_THREAD,
                array_values(array_unique(array_values($rootIds)))
            );
        }

        // Режим реакций у постов и комментариев настраивается отдельно.
        $canReact = $viewerId !== null || Settings::flag('reactions.guests');
        $reactionMode = ReactionSettings::mode('post');
        $reactionKinds = ReactionSettings::kinds('post');
        $reactionsEnabled = $reactionMode !== ReactionSettings::OFF && $canReact;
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
            $commentId = (int) $commentRow['id'];
            $rootId = $rootIds[$commentId] ?? $commentId;

            $commentRow['can_edit'] = $policy->canEdit($commentRow);
            $commentRow['can_delete'] = $policy->canDelete($commentRow)
                && !$policy->authorDeleteBlockedByReplies($commentRow, $approved);
            $commentRow['can_moderate'] = $policy->canModerate();
            $commentRow['is_author'] = $policy->isAuthor($commentRow);
            $commentRow['thread_root_id'] = $rootId;
            $commentRow['can_subscribe'] = $commentsMode !== 'flat' && $viewerId !== null;
            $commentRow['viewer_subscribed'] = isset($subscribedRoots[$rootId]);
        }
        unset($commentRow);

        $commentsReactions = ReactionSettings::enabled('comment') && $canReact;
        if (($commentsReactions || $commentsSort === CommentOrder::BEST) && $approved !== []) {
            $commentIds = array_map(static fn (array $c): int => (int) $c['id'], $approved);
            $counts = Reaction::countsForTargets('comment', $commentIds);
            $mine = $commentsReactions
                ? Reaction::actorKindsFor('comment', $commentIds, ActorKey::forVisitor($viewerId))
                : [];
            foreach ($approved as &$c) {
                $id = (int) $c['id'];
                $c['score'] = array_sum($counts[$id] ?? []);
                if ($commentsReactions) {
                    $c['reaction_counts'] = $counts[$id] ?? [];
                    $c['reaction_actor'] = $mine[$id] ?? null;
                }
            }
            unset($c);
        }

        $commentTree = $commentsMode === 'flat' ? $approved : Comment::tree($approved);
        $orderedComments = CommentOrder::sort($commentTree, $commentsSort);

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
                        // Снятая галочка «в sitemap» или платный доступ убирают запись из индекса.
                        'robots' => (int) ($post['in_sitemap'] ?? 1) === 1
                            && PostAccess::normalizeVisibility((string) ($post['visibility'] ?? PostAccess::PUBLIC)) === PostAccess::PUBLIC
                            && !PostAccess::requiresPurchase($post) ? null : 'noindex, follow',
                    ],
                    'post' => $post,
                    'post_title' => $postTitle,
                    'content_html' => $content,
                    'toc' => $renderer->headings($rawContent),
                    'related' => PostContent::decorate(PostQuery::related((int) $post['id'], 3)),
                    'tags' => Taxonomy::forPost((int) $post['id']),
                    'mentions' => \App\Models\Settings::flag('webmention.enabled') ? Webmention::approvedForPost((int) $post['id']) : [],
                    'comments' => $orderedComments,
                    'comments_flat' => $commentsMode === 'flat',
                    'comments_sort' => $commentsSort,
                    'comments_can_reply' => $canReply,
                    'comments_max_depth' => Settings::number('comments.max_depth', 1, 5),
                    'comments_count' => count($approved),
                    'comments_enabled' => $commentsEnabled,
                    'comments_closed' => $commentsClosed,
                    'comments_guests' => $commentsGuests,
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
        $this->applyVisibilityHeaders($page);

        $page['co_authors'] = \App\Models\PostAuthor::forPost((int) ($page['id'] ?? 0));

        return $this->container->viewFinder()->render(PostTypes::template('page') ?? 'blog/page', [
            'title' => (string) $page['title'],
            'seo' => [
                'title' => (string) (($page['seo_title'] ?? '') !== '' ? $page['seo_title'] : $page['title']),
                'description' => $this->seoDescription((string) ($page['seo_description'] ?? ''), [
                    'type' => 'page',
                    'page' => $page,
                ]),
                // Снятая галочка «в sitemap» убирает страницу и из индекса.
                'robots' => (int) ($page['in_sitemap'] ?? 1) === 1 && PostAccess::normalizeVisibility((string) ($page['visibility'] ?? PostAccess::PUBLIC)) === PostAccess::PUBLIC ? null : 'noindex, follow',
            ],
            'page' => $page,
            'content_html' => (new Shortcodes($this->container->hooks()))->expand(
                PostContent::contentHtml($page),
                $page
            ),
        ]);
    }

    /**
     * Текущий пользователь или null (гость).
     *
     * @return array<string, mixed>|null
     */
    private function viewer(): ?array
    {
        $auth = new AuthService();

        return $auth->check() ? $auth->user() : null;
    }

    /**
     * Непубличная запись не кэшируется и не индексируется.
     *
     * @param array<string, mixed> $post
     */
    private function applyVisibilityHeaders(array $post): void
    {
        if (PostAccess::normalizeVisibility((string) ($post['visibility'] ?? PostAccess::PUBLIC)) === PostAccess::PUBLIC
            && !PostAccess::requiresPurchase($post)) {
            return;
        }

        PageCache::disable();
        $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->response()->setHeader('Cache-Control', 'private, no-store');
    }

    /**
     * Страница платной записи без купленного доступа: только анонс.
     *
     * Полный текст не рендерится и не попадает в разметку страницы.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $viewer
     */
    private function renderPaidPost(array $post, ?array $viewer): string
    {
        $this->applyVisibilityHeaders($post);

        $price = PostAccess::price($post);
        $currency = PostAccess::currency($post);
        $priceText = LocaleFormatter::currency($price, $currency);

        $post = PostContent::decorate([$post])[0];

        FrontSession::start();
        $gateway = PaymentGateways::default();

        return $this->container->viewFinder()->render('blog/paid', [
            'hide_sidebar' => true,
            'title' => (string) $post['title'],
            'seo' => [
                'title' => (string) ($post['seo_title'] ?: $post['title']),
                'description' => $this->seoDescription((string) ($post['seo_description'] ?: $post['excerpt']), [
                    'type' => 'post',
                    'post' => $post,
                ]),
                'robots' => 'noindex, nofollow',
            ],
            'post' => $post,
            'price' => $price,
            'price_text' => $priceText,
            'currency' => $currency,
            'is_logged_in' => $viewer !== null,
            'gateway_label' => $gateway?->label(),
            'csrf' => Csrf::token(),
            'error' => Session::getFlash('payment_error'),
        ]);
    }

    /**
     * Форма ввода пароля для записи с visibility=password.
     *
     * Страница не кэшируется и не индексируется: содержимое записи не
     * раскрывается до проверки пароля.
     *
     * @param array<string, mixed> $post
     */
    private function passwordForm(array $post): string
    {
        PageCache::disable();
        $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->response()->setHeader('Cache-Control', 'private, no-store');

        $slug = (string) ($post['slug'] ?? '');
        $type = (string) ($post['type'] ?? 'post');

        return $this->container->viewFinder()->render('blog/password', [
            'hide_sidebar' => true,
            'title' => $this->t('post.password_title'),
            'seo' => [
                'title' => $this->t('post.password_title'),
                'description' => '',
                'robots' => 'noindex, nofollow',
            ],
            'post' => $post,
            'action' => PostTypes::url($type, $slug) . '/unlock',
            'error' => Session::getFlash('post_password_error'),
        ]);
    }

    /**
     * Проверка пароля записи (POST /{slug}/unlock).
     */
    public function unlock(string $slug): void
    {
        $target = null;
        foreach (PostTypes::routable() as $type => $config) {
            if (($config['route'] ?? '') !== '/{slug}') {
                continue;
            }
            $found = PostQuery::findPublishedAnyVisibility($type, $slug);
            if ($found !== null) {
                $target = $found;
                break;
            }
        }

        if ($target === null || !PostAccess::needsPassword($target)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $url = PostTypes::url((string) ($target['type'] ?? 'post'), (string) ($target['slug'] ?? $slug));
        $password = (string) ($this->request()->post('password')->asString() ?? '');

        if (!PostAccess::verifyPassword($target, $password)) {
            Session::setFlash('post_password_error', $this->t('post.password_wrong'));
            Redirect::to($url);
        }

        PostAccess::unlock($target);
        Redirect::to($url);
    }

    /**
     * Сбросить разблокировку записи (POST /{slug}/lock).
     */
    public function lock(string $slug): void
    {
        foreach (PostTypes::routable() as $type => $config) {
            if (($config['route'] ?? '') !== '/{slug}') {
                continue;
            }
            $found = PostQuery::findPublishedAnyVisibility($type, $slug);
            if ($found !== null) {
                PostAccess::lock((int) ($found['id'] ?? 0));
                Redirect::to(PostTypes::url($type, (string) ($found['slug'] ?? $slug)));
            }
        }

        throw new Http404NotFoundException($this->t('error.404.title'));
    }

    /**
     * Превью черновика по секретной ссылке: /preview/{id}/{token}.
     *
     * Ссылку можно отправить на вычитку до публикации. Токен производный
     * от ключа сайта, поэтому постоянный и не требует полей в базе.
     */
    public function preview(int $id, string $token): string
    {
        // Выборка с автором и обложкой: стандартная тема обращается к author_name.
        $post = PostAdminQuery::findById($id);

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
                'robots' => 'noindex, nofollow',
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
            'comments_sort' => CommentOrder::NEWEST,
            'comments_can_reply' => false,
            'comments_max_depth' => 1,
            'comments_count' => 0,
            'comments_enabled' => false,
            'comments_guests' => false,
            'comments_moderation' => false,
            'mentions' => [],
        ]);
    }
}
