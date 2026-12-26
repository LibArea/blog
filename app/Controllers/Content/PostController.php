<?php

declare(strict_types=1);

namespace App\Controllers\Content;

use App\Models\Post;
use App\Models\PostQuery;
use App\Models\PostContent;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentOrder;
use App\Services\Pagination\Paginator;
use App\Services\Comments\CommentService;
use App\Services\Content\PostTypes;
use App\Services\Content\PostAccess;
use App\Services\Content\PostTranslations;
use App\Services\Content\PostViewData;
use App\Services\Content\Shortcodes;
use App\Services\I18n\LocaleFormatter;
use App\Services\Payments\PaymentGateways;
use App\Services\Security\Csrf;
use App\Services\Session\FrontSession;
use App\Services\EditorJsRenderer;
use App\Controllers\Concerns\FiltersSeo;
use App\Controllers\Concerns\Translates;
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
     * Тип выбирается по реестру: ищем среди типов с этим маршрутом одним
     * запросом в порядке приоритета, а не «если не пост — значит страница».
     * Новый тип с корневым адресом подключится сам, без правки этого метода.
     */
    public function post(string $slug): string
    {
        $types = [];
        foreach (PostTypes::routable() as $type => $config) {
            if (($config['route'] ?? '') === '/{slug}') {
                $types[] = (string) $type;
            }
        }

        $post = $this->container->postQuery()->findPublishedAnyVisibilityAmong($types, $slug);
        if ($post !== null) {
            $type = (string) ($post['type'] ?? '');

            if (PostQuery::isFallbackLocale($post)) {
                Redirect::to(PostTypes::url(
                    $type,
                    (string) ($post['slug'] ?? $slug),
                    (string) ($post['locale'] ?? '')
                ), 301);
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
        $moved = $this->container->postSlug()->target($slug, \App\Services\I18n\ContentLocale::current());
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
        $commentsSort = (string) ($this->request()->get('comments')?->asString() ?? '');

        return $this->container->viewFinder()->render(
            PostTypes::template('post') ?? 'blog/post',
            PostViewData::build($post, $commentsSort)
        );
    }

    /**
     * Публичная страница типа `page`, найденная резолвером адреса.
     *
     * @param array<string, mixed> $page
     */
    private function renderPage(array $page): string
    {
        $this->applyVisibilityHeaders($page);

        $page['co_authors'] = $this->container->postAuthor()->forPost((int) ($page['id'] ?? 0));
        $translations = PostTranslations::translationsFor($page);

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
                ...PostTranslations::alternateSeo($page, $translations),
            ],
            'page' => $page,
            'language_links' => PostTranslations::languageLinks($page, $translations),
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
        $auth = $this->container->auth();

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
            'wide_content' => true,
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
            $found = $this->container->postQuery()->findPublishedAnyVisibility($type, $slug);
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
            $found = $this->container->postQuery()->findPublishedAnyVisibility($type, $slug);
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
     * от ключа сайта и версии ссылки (Post::rotatePreviewToken), поэтому
     * постоянный, пока владелец не перегенерирует его.
     * Шаблон и переменные выбираются по типу записи: запись, страница,
     * вопрос или тип записи из плагина.
     */
    public function preview(int $id, string $token): string
    {
        // Выборка с автором и обложкой: стандартная тема обращается к author_name.
        $post = $this->container->postAdminQuery()->findById($id);

        if ($post === null || !hash_equals($this->container->post()->previewToken($id), $token)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        // Черновик не должен попадать ни в кэш, ни в поиск.
        PageCache::disable();
        $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->response()->setHeader('Cache-Control', 'no-store');

        $post = PostContent::decorate([$post])[0];
        $type = (string) ($post['type'] ?? 'post');
        $rawContent = (string) ($post['content_json'] ?? '');
        $renderer = new EditorJsRenderer();
        $title = $this->t('post.preview_title');
        $seo = [
            'title' => $title,
            'description' => $this->seoDescription('', ['type' => $type, 'post' => $post]),
            'robots' => 'noindex, nofollow',
        ];

        if ($type === 'post') {
            return $this->container->viewFinder()->render(PostTypes::template('post') ?? 'blog/post', [
                'title' => $title,
                'seo' => $seo,
                'post' => $post,
                'post_title' => (string) $post['title'],
                'content_html' => $renderer->render($rawContent),
                'toc' => $renderer->headings($rawContent),
                'related' => [],
                'tags' => $this->container->taxonomy()->forPost((int) $post['id']),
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

        if ($type === 'page') {
            return $this->container->viewFinder()->render(PostTypes::template('page') ?? 'blog/page', [
                'title' => $title,
                'seo' => $seo,
                'page' => $post,
                'record' => $post,
                'record_title' => (string) $post['title'],
                'language_links' => [],
                'content_html' => $renderer->render($rawContent),
                'preview_mode' => true,
            ]);
        }

        // Вопрос и типы записей плагинов: те же переменные, что у публичной страницы типа.
        $template = PostTypes::template($type) ?? (PostTypes::template('post') ?? 'blog/post');
        $vars = [
            'title' => $title,
            'seo' => $seo,
            'type' => $type,
            'post' => $post,
            'record' => $post,
            'record_title' => (string) $post['title'],
            'question' => $post,
            'answer' => (string) $this->container->postMeta()->get((int) $post['id'], 'question_answer', ''),
            'fields' => $this->container->postMeta()->all((int) $post['id']),
            'content_html' => $renderer->render($rawContent),
            'toc' => $renderer->headings($rawContent),
            'tags' => $this->container->taxonomy()->forPost((int) $post['id']),
            'related' => [],
            'mentions' => [],
            'comments' => [],
            'comments_flat' => false,
            'comments_sort' => CommentOrder::NEWEST,
            'comments_can_reply' => false,
            'comments_max_depth' => 1,
            'comments_count' => 0,
            'comments_enabled' => false,
            'comments_guests' => false,
            'comments_moderation' => false,
            'preview_mode' => true,
            'language_links' => [],
        ];

        return $this->container->viewFinder()->render($template, $vars);
    }
}
