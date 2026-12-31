<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\PaginationInput;
use App\Controllers\Concerns\Translates;
use App\Models\EntryContent;
use App\Models\EntryQuery;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheTags;
use App\Services\Cache\PageCache;
use App\Services\Pagination\Paginator;
use App\Services\Security\Captcha;
use App\Services\Security\Csrf;
use App\Services\Security\SpamChecker;
use App\Services\Security\Throttle;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Request;

/**
 * Вопросы: публичный тип записей `question`.
 *
 * Отдельный контроллер, потому что у вопросов другой жизненный цикл:
 * приходят от гостя, ждут модерации, а показываются только если владелец
 * включил публичность (`types.question.public`).
 */
final class QuestionsController extends Controller
{
    use PaginationInput;
    use Translates;

    /** Сколько вопросов на страницу списка. */
    private const PER_PAGE = 15;

    /** Ограничение частоты отправки: попыток за окно. */
    private const RATE_LIMIT = 3;

    private const RATE_WINDOW = 600;

    /** Минимальная длина вопроса. */
    private const MIN_LENGTH = 20;

    /** Включён ли сбор вопросов вообще. */
    private function enabled(): bool
    {
        return $this->container->typedSettings()->flag('questions.enabled');
    }

    /** Список опубликованных вопросов. */
    public function index(): string
    {
        $this->requirePublic();

        $page = $this->pageNumber();

        [$pager, $entries] = Paginator::load(
            $page,
            self::PER_PAGE,
            fn (int $limit, int $offset): array => [
                $this->container->entryQuery()->publishedByTypePage('question', $limit, $offset),
                $this->container->entryQuery()->countPublishedByType('question'),
            ]
        );

        $entries = $this->container->entryContent()->decorate($entries);
        $bestPosts = $this->container->comment()->bestForPosts(array_map(
            static fn (array $p): int => (int) ($p['id'] ?? 0),
            $entries
        ));
        // Темы с полными записями в ленте (notebook) ждут готовый HTML.
        foreach ($entries as &$entry) {
            $entry['has_best_answer'] = isset($bestPosts[(int) ($entry['id'] ?? 0)]);
            $entry['content_html'] = empty($entry['is_locked']) ? $this->container->entryContent()->contentHtml($entry) : '';
        }
        unset($entry);
        PageCache::addTag(CacheTags::QUESTIONS);

        return $this->container->viewFinder()->render('questions/index', [
            'title' => $this->t('questions.title'),
            'seo' => [
                'title' => $this->t('questions.title'),
                'description' => $this->t('questions.meta_description'),
            ],
            'posts' => $entries,
            'pager' => $pager->toArray(),
        ]);
    }

    /** Страница вопроса. */
    public function show(string $slug): string
    {
        $this->requirePublic();

        $question = $this->container->entryQuery()->findPublishedByType('question', $slug);
        if ($question === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (EntryQuery::isFallbackLocale($question)) {
            $this->container->appRedirect()->to($this->container->entryTypes()->url('question', (string) $question['slug'], (string) ($question['locale'] ?? '')), 301);
        }

        $question = $this->container->entryContent()->decorate([$question])[0];
        PageCache::addTag(CacheTags::post((int) $question['id']));

        // Ответы — обычные комментарии к вопросу: страница собирается общим
        // способом, как у записи любого типа с включёнными комментариями.
        $commentsSort = (string) ($this->request()->get('comments')?->asString() ?? '');
        $vars = $this->container->entryViewData()->build($question, $commentsSort);

        return $this->container->viewFinder()->render('questions/post', array_merge($vars, [
            'title' => (string) $question['title'],
            'seo' => [
                'title' => (string) $question['title'],
                'description' => (string) EntryContent::cardExcerpt($question, null, $this->container->hooks()),
            ],
            'question' => $question,
        ]));
    }

    /** Форма «задать вопрос». */
    public function askForm(): string
    {
        if (!$this->enabled()) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $auth = $this->container->auth();
        $user = $auth->check() ? $auth->user() : null;

        return $this->container->viewFinder()->render('questions/ask', [
            'title' => $this->t('questions.ask_title'),
            'seo' => [
                'title' => $this->t('questions.ask_title'),
                'description' => $this->t('questions.ask_description'),
                // Форма не индексируется: дубль страницы без ценности для поиска.
                'robots' => 'noindex, follow',
            ],
            'user' => $user,
            'sent' => (string) $this->request()->get('sent')?->asString() === '1',
            'error' => (string) $this->request()->get('error')?->asString(''),
            'csrf' => Csrf::token(),
            'captcha' => $user === null && $this->container->captcha()->enabledFor('questions') ? $this->container->captcha()->widget('questions') : '',
        ]);
    }

    /** Приём вопроса (POST). */
    public function ask(): void
    {
        if (!$this->enabled()) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $request = $this->request();


        $honeypot = trim((string) $request->post('website')->asString());
        if ($honeypot !== '') {
            $this->container->appRedirect()->to(content_route('questions.ask') . '?sent=1');
        }

        if (!$this->container->throttle()->attempt('questions:' . Throttle::ip(), self::RATE_LIMIT, self::RATE_WINDOW)) {
            $this->container->appRedirect()->to(content_route('questions.ask') . '?error=too_many');
            return;
        }

        $auth = $this->container->auth();
        $user = $auth->check() ? $auth->user() : null;

        $name = trim((string) $request->post('name')->asString());
        $email = trim((string) $request->post('email')->asString());
        $title = trim((string) $request->post('title')->asString());
        $text = trim((string) $request->post('body')->asString());

        if ($user === null) {
            if (mb_strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->container->appRedirect()->to(content_route('questions.ask') . '?error=contacts');
                return;
            }
        }
        if (mb_strlen($title) < 5 || mb_strlen($text) < self::MIN_LENGTH) {
            $this->container->appRedirect()->to(content_route('questions.ask') . '?error=short');
            return;
        }

        $captcha = $this->container->captcha();
        if ($user === null && $captcha->enabledFor('questions')
            && !$captcha->verify((string) $request->post($captcha->fieldName())->asString())) {
            $this->container->appRedirect()->to(content_route('questions.ask') . '?error=captcha');
            return;
        }

        $started = $request->post('question_started')->asPositiveInt();
        $seconds = $started > 0 ? max(0, time() - $started) : null;

        $spam = $this->container->spamChecker()->check([
            'content' => $title . ' ' . $text,
            'is_guest' => $user === null,
            'seconds' => $seconds,
            'honeypot' => $honeypot,
            'links' => SpamChecker::linkCount($text),
        ]);

        if ($spam['verdict'] === SpamChecker::SPAM) {
            // Спам не сохраняем и не подсказываем боту, что его поймали.
            $this->container->appRedirect()->to(content_route('questions.ask') . '?sent=1');
            return;
        }

        $contentJson = (string) json_encode([
            'blocks' => [[
                'type' => 'paragraph',
                'data' => ['text' => $text],
            ]],
        ], JSON_UNESCAPED_UNICODE);

        $id = $this->container->entry()->createPost([
            'type' => 'question',
            'status' => 'pending',
            'title' => $title,
            'slug' => $this->container->entry()->uniqueSlug($title),
            'content_json' => $contentJson,
            'author_id' => (int) ($user['id'] ?? 0) ?: null,
            'published_at' => null,
        ]);

        $this->container->entryMeta()->set($id, 'question_name', $user['username'] ?? $name);
        $emailMeta = $this->container->entryTypes()->authorEmailMeta('question') ?: 'question_email';
        if ($email !== '') {
            $this->container->entryMeta()->set($id, $emailMeta, $email);
        }

        $this->container->notify()->questionPending($id, $title);

        $this->container->appSession()->setFlash('questions', $this->t('questions.thanks'));

        $this->container->appRedirect()->to(content_route('questions.ask') . '?sent=1');
    }

    /** Публичный список и страницы вопросов существуют только при включённой публичности. */
    private function requirePublic(): void
    {
        if (!$this->container->entryTypes()->isPublic('question')) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
    }
}
