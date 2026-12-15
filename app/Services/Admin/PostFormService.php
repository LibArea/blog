<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Db;
use App\Models\MenuItem;
use App\Models\Post;
use App\Models\PostAutosave;
use App\Models\Taxonomy;
use App\Services\Auth\AuthService;
use App\Services\Content\EditorJsSanitizer;
use App\Services\Security\Csrf;
use Hleb\Reference\RequestInterface;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Разбор и проверка форм записей и страниц.
 *
 * Собирает данные из запроса, нормализует контент, синхронизирует
 * таксономии и пункт меню, показывает флеш-сообщения об отложенной публикации.
 */
final class PostFormService
{
    /** @var \Closure(string, array<string, mixed>=): string */
    private \Closure $t;

    /** Причина отказа разбора контента: too_big | too_many_blocks | invalid | no_blocks. */
    private ?string $contentError = null;

    /**
     * @param \Closure(string, array<string, mixed>=): string $translator
     */
    public function __construct(
        private readonly RequestInterface $request,
        \Closure $translator,
    ) {
        $this->t = $translator;
    }

    /**
     * @return array<string, mixed>
     */
    public function validatePostData(?int $id = null): array
    {
        if (!Csrf::validate($this->request->post('csrf')->asString())) {
            Session::setFlash('admin_error', ($this->t)('error.session_expired'));
            Redirect::to('/admin');
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $title = trim((string) $this->request->post('title')->asString());
        $slug = trim((string) $this->request->post('slug')->asString());
        $status = (string) $this->request->post('status')->asString();
        $contentJson = $this->contentJson();
        if ($this->contentError !== null) {
            $this->failContent($title, $id, $id === null ? '/admin/posts/create' : '/admin/posts/' . $id . '/edit');
        }
        $tagsRaw = trim((string) $this->request->post('tags')->asString());
        $categoryId = $this->request->post('category_id')->asPositiveInt();
        $coverId = $this->request->post('cover_id')->asPositiveInt();

        if ($title === '') {
            Session::setFlash('admin_error', ($this->t)('admin.title_required'));
            Redirect::to($id === null ? '/admin/posts/create' : '/admin/posts/' . $id . '/edit');
        }

        // Slug из заголовка, если не задан; системные пути и уникальность.
        $slug = Post::uniqueSlug($slug !== '' ? $slug : $title, $id);

        $status = in_array($status, ['draft', 'published'], true) ? $status : 'draft';
        $publishedAt = $this->publishedAt($status);

        // Список тегов: строки через запятую.
        $tags = $tagsRaw === '' ? [] : array_values(array_filter(array_map(
            static fn (string $t) => trim($t),
            explode(',', $tagsRaw)
        )));

        return [
            'type' => 'post',
            'status' => $status,
            'title' => $title,
            'slug' => $slug,
            'excerpt' => trim((string) $this->request->post('excerpt')->asString()) ?: null,
            'content_json' => $contentJson !== '' ? $contentJson : null,
            'published_at' => $publishedAt,
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'cover_id' => $coverId > 0 ? $coverId : null,
            'tags' => $tags,
            'seo_title' => trim((string) $this->request->post('seo_title')->asString()) ?: null,
            'seo_description' => trim((string) $this->request->post('seo_description')->asString()) ?: null,
            'is_pinned' => $this->request->post('is_pinned')->asString() === '1' ? 1 : 0,
            'comments_closed' => $this->request->post('comments_closed')->asString() === '1' ? 1 : 0,
        ];
    }


    /** id таксономий поста: categories[] и массив имён тегов.
     * @return array{categories: array<int, int>, tags: array<int, string>}
     */
    public function postTaxonomyIds(int $postId): array
    {
        $cats = [];
        $tags = [];

        $rows = Taxonomy::forPostAllTypes($postId);
        foreach ($rows as $row) {
            if ($row['taxonomy'] === 'category') {
                $cats[] = (int) $row['id'];
            } else {
                $tags[] = $row['name'];
            }
        }

        return ['categories' => $cats, 'tags' => $tags];
    }


    /** Синхронизация категории и тегов поста.
     * @param array<int, string> $tags
     */
    public function syncTaxonomies(int $postId, ?int $categoryId, array $tags): void
    {
        Db::run("DELETE FROM `term_relationships` WHERE `post_id` = ?", [$postId]);

        // Категория.
        if ($categoryId !== null) {
            Db::run(
                "INSERT INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)",
                [$postId, $categoryId]
            );
        }

        // Теги: создать при отсутствии и привязать.
        foreach ($tags as $tagName) {
            if ($tagName === '') {
                continue;
            }
            $tag = Taxonomy::findBySlug(Taxonomy::TAG, Post::makeSlug($tagName));
            if ($tag === null) {
                $tid = Taxonomy::createTaxonomy(Taxonomy::TAG, $tagName);
            } else {
                $tid = (int) $tag['id'];
            }
            Db::run(
                "INSERT INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)",
                [$postId, $tid]
            );
        }
    }

    /**
     * Проверка полей страницы.
     *
     * @return array<string, mixed>
     */
    public function validatePageData(?int $id = null): array
    {
        if (!Csrf::validate($this->request->post('csrf')->asString())) {
            Session::setFlash('admin_error', ($this->t)('error.session_expired'));
            Redirect::to('/admin/pages');
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $title = trim((string) $this->request->post('title')->asString());
        if ($title === '') {
            Session::setFlash('admin_error', ($this->t)('admin.page_need_title'));
            Redirect::to($id === null ? '/admin/pages/create' : '/admin/pages/' . $id . '/edit');
        }

        $slugText = trim((string) $this->request->post('slug')->asString());
        $slug = Post::uniqueSlug($slugText !== '' ? $slugText : $title, $id);

        $status = (string) $this->request->post('status')->asString();
        $status = in_array($status, ['published', 'draft'], true) ? $status : 'draft';

        $seoTitle = trim((string) $this->request->post('seo_title')->asString());
        $seoDescription = trim((string) $this->request->post('seo_description')->asString());
        $contentJson = $this->contentJson();
        if ($this->contentError !== null) {
            $this->failContent($title, $id, $id === null ? '/admin/pages/create' : '/admin/pages/' . $id . '/edit');
        }

        return [
            'title' => mb_substr($title, 0, 200),
            'slug' => $slug,
            'excerpt' => null,
            'content_json' => $contentJson,
            'cover_id' => null,
            'seo_title' => $seoTitle === '' ? null : mb_substr($seoTitle, 0, 191),
            'seo_description' => $seoDescription === '' ? null : mb_substr($seoDescription, 0, 255),
            'in_sitemap' => $this->request->post('in_sitemap')->asString() === '1' ? 1 : 0,
            'status' => $status,
            'published_at' => $this->publishedAt($status),
        ];
    }

    /**
     * Данные записи произвольного типа (плагин/конфиг) из формы админки.
     *
     * Единая реализация для TypeRecordsController: проверка CSRF, заголовок,
     * уникальный slug, статус, дата публикации, нормализованный контент.
     *
     * @return array<string, mixed>
     */
    public function validateTypedData(string $type, ?int $id = null): array
    {
        $back = $id === null
            ? '/admin/type/' . $type . '/create'
            : '/admin/type/' . $type . '/' . $id . '/edit';

        if (!Csrf::validate($this->request->post('csrf')->asString())) {
            Session::setFlash('admin_error', ($this->t)('error.session_expired'));
            Redirect::to($back);
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $title = trim((string) $this->request->post('title')->asString());
        if ($title === '') {
            Session::setFlash('admin_error', ($this->t)('admin.title_required'));
            Redirect::to($back);
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $slugInput = trim((string) $this->request->post('slug')->asString());
        $status = trim((string) $this->request->post('status')->asString());
        $status = in_array($status, ['draft', 'published'], true) ? $status : 'draft';
        $contentJson = $this->contentJson();
        if ($this->contentError !== null) {
            $this->failContent($title, $id, $back);
        }

        return [
            'type' => $type,
            'status' => $status,
            'title' => $title,
            'slug' => Post::uniqueSlug($slugInput !== '' ? $slugInput : $title, $id),
            'excerpt' => trim((string) $this->request->post('excerpt')->asString()) ?: null,
            'content_json' => $contentJson,
            'published_at' => $this->publishedAt($status),
        ];
    }

    /**
     * Держать пункт меню в соответствии с галкой «добавить в меню».
     *
     * @param array<string, mixed> $data
     */
    public function syncPageMenu(int $id, array $data, ?string $oldSlug): void
    {
        $slug = (string) ($data['slug'] ?? '');
        if ($slug === '') {
            return;
        }

        $url = '/' . $slug;
        $wantsMenu = $this->request->post('in_menu')->asString() === '1';

        // Если адрес сменился, старый пункт меню надо либо переименовать, либо убрать.
        $existing = MenuItem::findByUrl($url);
        if ($existing === null && $oldSlug !== null) {
            $existing = MenuItem::findByUrl('/' . $oldSlug);
        }

        if ($wantsMenu) {
            $label = mb_substr((string) ($data['title'] ?? ''), 0, 100) ?: $slug;

            if ($existing !== null) {
                MenuItem::update((int) $existing['id'], $label, $url, (bool) $existing['is_active']);
            } else {
                MenuItem::create($label, $url);
            }

            return;
        }

        if ($existing !== null) {
            MenuItem::delete((int) $existing['id']);
        }
    }


    /**
     * Подсказка после сохранения, если публикация отложена на будущую дату.
     *
     * @param array<string, mixed> $data
     */
    public function flashSchedule(array $data): void
    {
        if (($data['status'] ?? '') !== 'published' || empty($data['published_at'])) {
            return;
        }

        $timestamp = strtotime((string) $data['published_at']);
        if ($timestamp === false || $timestamp <= time()) {
            return;
        }

        Session::setFlash('admin', ($this->t)('admin.post_scheduled_flash', [
            'datetime' => date('d.m.Y H:i', $timestamp),
        ]));
    }

    /**
     * JSON-контент EditorJS из POST.
     *
     * Значение берётся без HTML-экранирования: `asString()` прогоняет данные
     * через hl_clear_tags(), который превращает кавычки в `&quot;` и ломает JSON.
     * Возвращается только корректный JSON с массивом blocks, иначе null.
     */
    public function contentJson(): ?string
    {
        $this->contentError = null;
        $raw = $this->request->post('content_json')->value();
        $value = trim(is_string($raw) ? $raw : '');

        if ($value === '') {
            return null;
        }

        $decoded = json_decode($value, true);
        if (!is_array($decoded) || !isset($decoded['blocks']) || !is_array($decoded['blocks'])) {
            $this->contentError = 'invalid';

            return null;
        }

        // Нормализуем блоки до сохранения: неизвестные типы, опасные ссылки
        // и служебные поля в базу не попадают.
        $checked = (new EditorJsSanitizer())->sanitizeChecked($value);
        if ($checked['json'] === null && $checked['error'] !== null) {
            $this->contentError = $checked['error'];

            return null;
        }

        return $checked['json'];
    }

    /** Код ошибки разбора контента (null — ошибки нет). */
    public function contentError(): ?string
    {
        return $this->contentError;
    }

    /**
     * Показать причину отказа в содержимом и вернуть в форму, сохранив
     * присланный текст в автосохранении редактора (для существующей записи).
     */
    private function failContent(string $title, ?int $postId, string $back): never
    {
        $raw = $this->request->post('content_json')->value();
        $raw = is_string($raw) ? trim($raw) : '';
        $excerpt = trim((string) $this->request->post('excerpt')->asString()) ?: null;

        if ($postId !== null && $postId > 0 && $raw !== '') {
            PostAutosave::save($postId, [
                'title' => $title,
                'excerpt' => $excerpt,
                'content_json' => $raw,
            ], (int) (new AuthService())->id());
        }

        $key = match ($this->contentError) {
            'too_big' => 'admin.content_too_big',
            'too_many_blocks' => 'admin.content_too_many_blocks',
            default => 'admin.content_invalid',
        };

        Session::setFlash('admin_error', ($this->t)($key));
        Redirect::to($back);
        throw new \RuntimeException('Редирект не выполнен.');
    }


    /**
     * Дата публикации из формы: пустое значение при статусе «published» —
     * публикация сейчас (дату ставит база), будущая дата — запись в расписании.
     */
    public function publishedAt(string $status): ?string
    {
        if ($status !== 'published') {
            return null;
        }

        $input = trim((string) $this->request->post('published_at')->asString());
        if ($input === '') {
            // Дату поставит база (NOW()) — по тем же часам, по которым
            // проверяется публикация.
            return null;
        }

        $timestamp = strtotime($input);

        return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
    }
}
