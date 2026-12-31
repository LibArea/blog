<?php

declare(strict_types=1);

namespace App\Controllers\Content;

use App\Models\Entry;
use App\Models\EntryQuery;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\Comments\CommentActions;
use App\Services\Pagination\Paginator;
use App\Services\Comments\CommentService;
use App\Services\Content\EntryAccess;
use App\Services\Content\EntryTranslations;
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

/**
 * Публичная запись: страница типа с корневым адресом, страница-страница и превью черновика.
 */
final class EntryController extends Controller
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
        foreach ($this->container->entryTypes()->routable() as $type => $config) {
            if (($config['route'] ?? '') === '/{slug}') {
                $types[] = (string) $type;
            }
        }

        $post = $this->container->entryQuery()->findPublishedAnyVisibilityAmong($types, $slug);
        if ($post !== null) {
            $type = (string) ($post['type'] ?? '');

            if (EntryQuery::isFallbackLocale($post)) {
                $this->container->appRedirect()->to($this->container->entryTypes()->url(
                    $type,
                    (string) ($post['slug'] ?? $slug),
                    (string) ($post['locale'] ?? '')
                ), 301);
            }

            $viewer = $this->viewer();
            if (EntryAccess::needsPassword($post) && !$this->container->entryAccess()->canSeePage($post, $viewer)) {
                return $this->passwordForm($post);
            }
            if (!$this->container->entryAccess()->canSeePage($post, $viewer)) {
                throw new Http404NotFoundException($this->t('error.404.title'));
            }
            if (EntryAccess::requiresPurchase($post) && !$this->container->entryAccess()->canView($post, $viewer)) {
                return $this->renderPaidPost($post, $viewer);
            }

            return $type === 'page' ? $this->renderPage($post) : $this->renderPost($post);
        }

        // Прежний адрес записи после смены slug: 301 на текущий адрес.
        $moved = $this->container->entrySlug()->target($slug, \App\Services\I18n\ContentLocale::current());
        if ($moved !== null) {
            $route = (string) ($this->container->entryTypes()->routable()[$moved['type']]['route'] ?? '');
            if ($route === '/{slug}') {
                $this->container->appRedirect()->to($this->container->entryTypes()->url($moved['type'], $moved['slug']), 301);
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
        if ($this->container->entryViews()->record($postId)) {
            $post['views'] = (int) ($post['views'] ?? 0) + 1;
        }

        $post = $this->container->entryContent()->decorate([$post])[0];
        $commentsSort = (string) ($this->request()->get('comments')?->asString() ?? '');

        return $this->container->viewFinder()->render(
            $this->container->entryTypes()->template('post') ?? 'blog/post',
            $this->container->entryViewData()->build($post, $commentsSort)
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

        $page['co_authors'] = $this->container->entryAuthor()->forPost((int) ($page['id'] ?? 0));
        $translations = $this->container->entryTranslations()->translationsFor($page);

        return $this->container->viewFinder()->render($this->container->entryTypes()->template('page') ?? 'blog/page', [
            'title' => (string) $page['title'],
            'seo' => [
                'title' => (string) (($page['seo_title'] ?? '') !== '' ? $page['seo_title'] : $page['title']),
                'description' => $this->seoDescription((string) ($page['seo_description'] ?? ''), [
                    'type' => 'page',
                    'page' => $page,
                ]),
                // Снятая галочка «в sitemap» убирает страницу и из индекса.
                'robots' => (int) ($page['in_sitemap'] ?? 1) === 1 && EntryAccess::normalizeVisibility((string) ($page['visibility'] ?? EntryAccess::PUBLIC)) === EntryAccess::PUBLIC ? null : 'noindex, follow',
                ...EntryTranslations::alternateSeo($page, $translations),
            ],
            'page' => $page,
            'language_links' => EntryTranslations::languageLinks($page, $translations),
            'content_html' => (new Shortcodes($this->container->hooks()))->expand(
                $this->container->entryContent()->contentHtml($page),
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
        if (EntryAccess::normalizeVisibility((string) ($post['visibility'] ?? EntryAccess::PUBLIC)) === EntryAccess::PUBLIC
            && !EntryAccess::requiresPurchase($post)) {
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

        $price = EntryAccess::price($post);
        $currency = EntryAccess::currency($post);
        $priceText = LocaleFormatter::currency($price, $currency);

        $post = $this->container->entryContent()->decorate([$post])[0];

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
            'error' => $this->container->appSession()->getFlash('payment_error'),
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
            'action' => $this->container->entryTypes()->url($type, $slug) . '/unlock',
            'error' => $this->container->appSession()->getFlash('post_password_error'),
        ]);
    }

    /**
     * Проверка пароля записи (POST /{slug}/unlock).
     */
    public function unlock(string $slug): void
    {
        $target = null;
        foreach ($this->container->entryTypes()->routable() as $type => $config) {
            if (($config['route'] ?? '') !== '/{slug}') {
                continue;
            }
            $found = $this->container->entryQuery()->findPublishedAnyVisibility($type, $slug);
            if ($found !== null) {
                $target = $found;
                break;
            }
        }

        if ($target === null || !EntryAccess::needsPassword($target)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $url = $this->container->entryTypes()->url((string) ($target['type'] ?? 'post'), (string) ($target['slug'] ?? $slug));
        $password = (string) ($this->request()->post('password')->asString() ?? '');

        if (!EntryAccess::verifyPassword($target, $password)) {
            $this->container->appSession()->setFlash('post_password_error', $this->t('post.password_wrong'));
            $this->container->appRedirect()->to($url);
        }

        $this->container->entryAccess()->unlock($target);
        $this->container->appRedirect()->to($url);
    }

    /**
     * Сбросить разблокировку записи (POST /{slug}/lock).
     */
    public function lock(string $slug): void
    {
        foreach ($this->container->entryTypes()->routable() as $type => $config) {
            if (($config['route'] ?? '') !== '/{slug}') {
                continue;
            }
            $found = $this->container->entryQuery()->findPublishedAnyVisibility($type, $slug);
            if ($found !== null) {
                $this->container->entryAccess()->lock((int) ($found['id'] ?? 0));
                $this->container->appRedirect()->to($this->container->entryTypes()->url($type, (string) ($found['slug'] ?? $slug)));
            }
        }

        throw new Http404NotFoundException($this->t('error.404.title'));
    }

    /**
     * Превью черновика по секретной ссылке: /preview/{id}/{token}.
     *
     * Ссылку можно отправить на вычитку до публикации. Токен производный
     * от ключа сайта и версии ссылки (Entry::rotatePreviewToken), поэтому
     * постоянный, пока владелец не перегенерирует его.
     * Шаблон и переменные выбираются по типу записи: запись, страница,
     * вопрос или тип записи из плагина.
     */
    public function preview(int $id, string $token): string
    {
        // Выборка с автором и обложкой: стандартная тема обращается к author_name.
        $post = $this->container->entryAdminQuery()->findById($id);

        if ($post === null || !hash_equals($this->container->entry()->previewToken($id), $token)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        // Черновик не должен попадать ни в кэш, ни в поиск.
        PageCache::disable();
        $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->response()->setHeader('Cache-Control', 'no-store');

        $post = $this->container->entryContent()->decorate([$post])[0];
        $type = (string) ($post['type'] ?? 'post');
        $rawContent = (string) ($post['content_json'] ?? '');
        $renderer = $this->container->editorJsRenderer();
        $title = $this->t('post.preview_title');
        $seo = [
            'title' => $title,
            'description' => $this->seoDescription('', ['type' => $type, 'post' => $post]),
            'robots' => 'noindex, nofollow',
        ];

        if ($type === 'post') {
            return $this->container->viewFinder()->render($this->container->entryTypes()->template('post') ?? 'blog/post', [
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
                'comments_sort' => $this->container->entryTypes()->commentsSort('post'),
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
            return $this->container->viewFinder()->render($this->container->entryTypes()->template('page') ?? 'blog/page', [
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
        $template = $this->container->entryTypes()->template($type) ?? ($this->container->entryTypes()->template('post') ?? 'blog/post');
        $vars = [
            'title' => $title,
            'seo' => $seo,
            'type' => $type,
            'post' => $post,
            'record' => $post,
            'record_title' => (string) $post['title'],
            'question' => $post,
            'fields' => $this->container->entryMeta()->all((int) $post['id']),
            'content_html' => $renderer->render($rawContent),
            'toc' => $renderer->headings($rawContent),
            'tags' => $this->container->taxonomy()->forPost((int) $post['id']),
            'related' => [],
            'mentions' => [],
            'comments' => [],
            'comments_flat' => false,
            'comments_sort' => $this->container->entryTypes()->commentsSort($type),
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
