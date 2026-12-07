<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Comment;
use App\Models\Post;
use App\Models\Settings;
use App\Models\Taxonomy;
use App\Services\Auth\AuthService;
use App\Services\Cache\PageCache;
use App\Services\EditorJsRenderer;
use App\Services\I18n\TranslatorService;
use App\Services\Security\Captcha;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Публичная часть блога: один пост, поиск, архив, категории, теги.
 */
final class BlogController extends Controller
{
    /** Перевод строки интерфейса. */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }

    /**
     * Страница со списком всех категорий.
     */
    public function categories(): string
    {
        return $this->container->viewFinder()->render('blog/categories', [
            'title' => $this->t('categories.title'),
            'categories' => Taxonomy::all(Taxonomy::CATEGORY),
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
        $offset = ($page - 1) * $perPage;

        $posts = Post::decorate(Taxonomy::posts(Taxonomy::CATEGORY, $slug, $perPage, $offset));
        $total = Taxonomy::countPosts(Taxonomy::CATEGORY, $slug);

        return $this->container->viewFinder()->render('blog/category', [
            'title' => (string) $category['name'],
            'category' => $category,
            'posts' => $posts,
            'pager' => [
                'page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'total' => $total,
            ],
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
        $offset = ($page - 1) * $perPage;

        $posts = Post::decorate(Taxonomy::posts(Taxonomy::TAG, $slug, $perPage, $offset));
        $total = Taxonomy::countPosts(Taxonomy::TAG, $slug);

        return $this->container->viewFinder()->render('blog/tag', [
            'title' => (string) $tag['name'],
            'tag' => $tag,
            'posts' => $posts,
            'pager' => [
                'page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'total' => $total,
            ],
        ]);
    }

    /**
     * Показ одного поста по slug.
     */
    public function post(string $slug): string
    {
        $post = Post::findBySlug($slug);

        if ($post === null) {
            // Не запись — возможно, публичная страница (/pravila, /o-bloge).
            return $this->renderPage($slug);
        }

        $post = Post::decorate([$post])[0];

        $hooks = $this->container->hooks();
        $content = $hooks->applyFilters('post.content', Post::contentHtml($post), $post);
        $postTitle = (string) $hooks->applyFilters('post.title', (string) $post['title'], $post);

        $rawContent = (string) ($post['content_json'] ?? '');
        $renderer = new EditorJsRenderer();

        $approved = Comment::approvedForPost((int) $post['id']);
        $commentsMode = Settings::value('comments.mode') === 'flat' ? 'flat' : 'threaded';
        $canReply = (new AuthService())->check();

        return $this->container->viewFinder()->render('blog/post', [
            'title' => (string) ($post['seo_title'] ?: $postTitle),
            'seo' => [
                'title' => (string) ($post['seo_title'] ?: $postTitle),
                'description' => (string) ($post['seo_description'] ?: $post['excerpt']),
                // Обложка или первая картинка текста — чтобы превью в соцсетях было у записи.
                'image' => (string) (($post['cover_path'] ?? '') !== '' ? $post['cover_path'] : (\App\Models\Post::firstContentImage($post['content_json'] ?? null) ?? '')),
            ],
            'post' => $post,
            'post_title' => $postTitle,
            'content_html' => $content,
            'toc' => $renderer->headings($rawContent),
            'related' => Post::related((int) $post['id'], 3),
            'tags' => Taxonomy::forPost((int) $post['id']),
            'comments' => $commentsMode === 'flat' ? $approved : Comment::tree($approved),
            'comments_flat' => $commentsMode === 'flat',
            'comments_can_reply' => $canReply,
            'comments_max_depth' => Settings::number('comments.max_depth', 1, 5),
            'comments_count' => count($approved),
            'comments_enabled' => Settings::flag('comments.enabled'),
            'comments_guests' => Settings::flag('comments.guests_allowed'),
            'comments_moderation' => Settings::flag('comments.moderation'),
        ]);
    }

    /** Публичная страница: /{slug}, если записи с таким адресом нет. */
    private function renderPage(string $slug): string
    {
        $page = Post::findPageBySlug($slug);

        if ($page === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $this->container->viewFinder()->render('blog/page', [
            'title' => (string) $page['title'],
            'seo' => [
                'title' => (string) (($page['seo_title'] ?? '') !== '' ? $page['seo_title'] : $page['title']),
                'description' => (string) (($page['seo_description'] ?? '') !== '' ? $page['seo_description'] : ''),
            ],
            'page' => $page,
            'content_html' => Post::contentHtml($page),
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
        $post = Post::findForEdit($id);

        if ($post === null || !hash_equals(Post::previewToken($id), $token)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        // Черновик не должен попадать ни в кэш, ни в поиск.
        PageCache::disable();
        $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->response()->setHeader('Cache-Control', 'no-store');

        $post = Post::decorate([$post])[0];
        $rawContent = (string) ($post['content_json'] ?? '');
        $renderer = new EditorJsRenderer();

        return $this->container->viewFinder()->render('blog/post', [
            'title' => $this->t('post.preview_title'),
            'seo' => [
                'title' => $this->t('post.preview_title'),
                'description' => '',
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
        $postSlug = trim((string) $this->request()->post('slug')->asString());
        $back = '/' . ltrim($postSlug, '/') . '#comments';

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('comment_error', $this->t('error.session_expired'));
            Redirect::to($back);
        }

        // Простейший анти-спам: скрытое поле-ловушка должно быть пустым.
        if (trim((string) $this->request()->post('website')->asString()) !== '') {
            Redirect::to($back);
        }

        if (Captcha::enabledFor('comment') && !Captcha::verify((string) $this->request()->post(Captcha::fieldName())->asString())) {
            Session::setFlash('comment_error', $this->t('error.not_robot'));

            Redirect::to($back);
        }

        // Не больше 5 комментариев с одного адреса за 10 минут.
        if (!Throttle::attempt('comment:' . Throttle::ip(), 5, 600)) {
            Session::setFlash('comment_error', $this->t('comment.too_many'));

            Redirect::to($back);
        }

        $content = trim((string) $this->request()->post('content')->asString());
        $minLength = Settings::number('comments.min_length', 1, 500);
        if (mb_strlen($content) < $minLength) {
            Session::setFlash('comment_error', $this->t('comment.too_short'));
            Redirect::to($back);
        }
        $content = mb_substr($content, 0, 5000);

        $post = Post::findBySlug($postSlug);
        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $auth = new AuthService();
        $user = $auth->check() ? $auth->user() : null;

        if ($user === null && !Settings::flag('comments.guests_allowed')) {
            Session::setFlash('comment_error', $this->t('comment.reg_only'));
            Redirect::to($back);
        }

        $authorName = $user['username'] ?? trim((string) $this->request()->post('author_name')->asString());
        $authorEmail = $user['email'] ?? trim((string) $this->request()->post('author_email')->asString());

        if ($authorName === '' || ($user === null && !filter_var($authorEmail, FILTER_VALIDATE_EMAIL))) {
            Session::setFlash('comment_error', $this->t('comment.need_name_email'));
            Redirect::to($back);
        }

        // Где можно отвечать: гости пишут только в саму запись, ответы — для вошедших.
        $parentId = $this->normalizeParent(
            $this->request()->post('parent_id')->asPositiveInt(),
            (int) $post['id'],
            $user !== null
        );

        if ($parentId === -1) {
            Session::setFlash('comment_error', $this->t('comment.guest_reply_forbidden'));
            Redirect::to($back);
        }

        // Плагин может пометить комментарий спамом: true — не сохраняем.
        $isSpam = (bool) $this->container->hooks()->applyFilters('comment.spam_check', false, [
            'post_id' => (int) $post['id'],
            'author_name' => $authorName,
            'author_email' => $authorEmail,
            'content' => $content,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ]);

        if ($isSpam) {
            Session::setFlash('comment_error', $this->t('comment.spam_rejected'));
            Redirect::to($back);
        }

        Comment::create([
            'post_id' => (int) $post['id'],
            'parent_id' => $parentId > 0 ? $parentId : null,
            'user_id' => $user['id'] ?? null,
            'author_name' => mb_substr($authorName, 0, 100),
            'author_email' => mb_substr((string) $authorEmail, 0, 150),
            'content' => $content,
            'status' => Settings::flag('comments.moderation') ? Comment::STATUS_PENDING : Comment::STATUS_APPROVED,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);

        $this->container->hooks()->doAction('comment.created', (int) $post['id'], $content);

        $this->notifyAboutComment($post, $authorName, $content);

        Session::setFlash(
            'comment_success',
            Settings::flag('comments.moderation')
                ? $this->t('comment.done_pending')
                : $this->t('comment.done_published')
        );
        Redirect::to($back);
    }

    /**
     * Письмо администратору о новом комментарии (если почта настроена).
     */
    private function notifyAboutComment(array $post, string $author, string $content): void
    {
        if (!Settings::flag('mail.notify_comments')) {
            return;
        }

        $to = Settings::value('mail.notify_email');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !\App\Services\Mail\Mailer::configured()) {
            return;
        }

        try {
            $link = \App\Services\Http\Url::absolute('/admin/comments');
            $title = htmlspecialchars((string) $post['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $authorName = htmlspecialchars($author, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $bodyText = nl2br(htmlspecialchars(mb_substr($content, 0, 1000), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $linkHtml = '<a href="' . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . htmlspecialchars($this->t('comment.mail_open_moderation'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</a>';
            $body = $this->t('comment.mail_intro', ['title' => '«' . $title . '»'])
                . '<p><b>' . $authorName . ':</b><br>' . $bodyText . '</p><p>' . $linkHtml . '</p>';

            \App\Services\Mail\Mailer::send($to, $this->t('comment.mail_subject'), $body);
        } catch (\Throwable) {
            // Уведомление не должно мешать публикации комментария.
        }
    }

    /**
     * Страница поиска.
     */
    public function search(): string
    {
        $query = trim((string) $this->request()->get('q')?->asString() ?? '');

        $perPage = max(1, (int) Settings::get('site.posts_per_page', 10));
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $offset = ($page - 1) * $perPage;

        $results = [];
        $total = 0;

        if ($query !== '') {
            $results = Post::decorate(Post::search($query, $perPage, $offset));
            $total = Post::countSearch($query);
        }

        return $this->container->viewFinder()->render('blog/search', [
            'title' => $this->t('search.title'),
            'query' => $query,
            'results' => $results,
            'pager' => [
                'page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'total' => $total,
            ],
        ]);
    }

    /**
     * Архив: список месяцев или посты за выбранный месяц.
     */
    public function archive(?int $year = null, ?int $month = null): string
    {
        if ($year !== null && $month !== null) {
            $posts = Post::decorate(Post::byYearMonth($year, $month));

            return $this->container->viewFinder()->render('blog/archive', [
                'title' => $this->t('archive.page_title', [
                    'year' => (string) $year,
                    'month' => \str_pad((string) $month, 2, '0', STR_PAD_LEFT),
                ]),
                'posts' => $posts,
                'year' => $year,
                'month' => $month,
                'months' => Post::archiveMonths(),
            ]);
        }

        return $this->container->viewFinder()->render('blog/archive', [
            'title' => $this->t('archive.title'),
            'posts' => [],
            'year' => null,
            'month' => null,
            'months' => Post::archiveMonths(),
        ]);
    }

    /**
     * Определить родителя нового комментария с учётом режима и глубины.
     *
     * @return int 0 — корневой комментарий, >0 — id родителя, -1 — действие запрещено
     */
    private function normalizeParent(int $parentId, int $postId, bool $isRegistered): int
    {
        if ($parentId <= 0) {
            return 0;
        }

        // Обычный (плоский) режим — вся переписка одним списком.
        if (Settings::value('comments.mode') === 'flat') {
            return 0;
        }

        // Гости отвечают только на саму запись.
        if (!$isRegistered) {
            return -1;
        }

        $parent = Comment::find($parentId);
        if ($parent === null || (int) $parent['post_id'] !== $postId) {
            return 0;
        }

        $maxDepth = Settings::number('comments.max_depth', 1, 5);
        $parentDepth = Comment::depth($parentId);

        // Ответ глубже лимита крепим к последнему разрешённому уровню.
        if ($parentDepth + 1 > $maxDepth) {
            return Comment::ancestorAtDepth($parentId, $maxDepth - 1) ?? 0;
        }

        return $parentId;
    }
}
