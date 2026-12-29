<?php

declare(strict_types=1);

namespace App\Controllers\Content;

use App\Services\Cache\CacheTags;
use App\Services\Cache\PageCache;
use App\Services\Hooks\Hooks;
use App\Controllers\Concerns\ListingPrivacy;
use App\Controllers\Concerns\PaginationInput;
use App\Controllers\Concerns\Translates;
use App\Services\Feed\FeedVisibility;
use App\Models\EntryContent;
use App\Models\EntryQuery;
use App\Services\Content\EntryTypes;
use App\Services\Pagination\Paginator;
use App\Services\Content\Shortcodes;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;

/**
 * Публичные страницы типа записи, объявленного плагином.
 *
 * Плагину не нужно писать свой рендер: контроллер берёт адрес, шаблон и флаги
 * из реестра `EntryTypes`. Достаточно двух маршрутов и наследника с именем типа:
 *
 *   final class ReviewController extends TypeController
 *   {
 *       protected function type(): string { return 'review'; }
 *   }
 *
 * Шаблон получает `post` (или `posts` в списке), `content_html`, `fields`
 * (все метаданные записи) и `seo`; в списке ещё `pager`.
 */
abstract class TypeController extends Controller
{
    use ListingPrivacy;
    use PaginationInput;
    use Translates;

    /** Имя типа из конфига плагина. */
    abstract protected function type(): string;

    /** Список опубликованных записей типа. */
    public function index(): string
    {
        $type = $this->type();
        $template = $this->listTemplate($type);

        $page = $this->pageNumber();
        $perPage = $this->postsPerPage();
        $viewer = FeedVisibility::viewer();
        $condition = FeedVisibility::condition($viewer, FeedVisibility::SCOPE_TYPE);

        [$pager, $posts] = Paginator::load(
            $page,
            $perPage,
            fn (int $limit, int $offset): array => [
                $this->container->entryQuery()->publishedByTypePage($type, $limit, $offset, $condition),
                $this->container->entryQuery()->countPublishedByType($type, $condition),
            ]
        );

        $posts = EntryContent::decorate($posts, $viewer);
        $this->protectListing($posts, $viewer);
        PageCache::addTag(CacheTags::listingType($type));
        $title = $this->label($type);

        return $this->container->viewFinder()->render($template, [
            'title' => $title,
            'seo' => ['title' => $title],
            'type' => $type,
            'posts' => $posts,
            'pager' => $pager->toArray(),
        ]);
    }

    /** Страница одной записи типа. */
    public function show(string $slug): string
    {
        $type = $this->type();
        $template = $this->template($type);

        $post = $this->container->entryQuery()->findPublishedByType($type, $slug);
        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (EntryQuery::isFallbackLocale($post)) {
            Redirect::to(EntryTypes::url($type, (string) $post['slug'], (string) ($post['locale'] ?? '')), 301);
        }

        $post = EntryContent::decorate([$post])[0];
        PageCache::addTag(CacheTags::post((int) $post['id']));
        $hooks = $this->container->hooks();

        $content = (new Shortcodes($hooks))->expand(
            (string) $hooks->applyFilters(Hooks::FILTER_POST_CONTENT, EntryContent::contentHtml($post), $post),
            $post
        );

        $title = (string) $hooks->applyFilters(Hooks::FILTER_POST_TITLE, (string) $post['title'], $post);

        return $this->container->viewFinder()->render($template, [
            'title' => $title,
            'seo' => [
                'title' => $title,
                'description' => (string) EntryContent::cardExcerpt($post),
            ],
            'type' => $type,
            'post' => $post,
            'content_html' => $content,
            'fields' => $this->container->entryMeta()->all((int) $post['id']),
        ]);
    }

    /** Тип должен быть объявлен и виден читателям. */
    private function guard(string $type): void
    {
        if (!EntryTypes::exists($type) || !EntryTypes::isPublic($type)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
    }

    private function template(string $type): string
    {
        $this->guard($type);
        $template = EntryTypes::template($type);
        if ($template === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $template;
    }

    private function listTemplate(string $type): string
    {
        $this->guard($type);
        $template = EntryTypes::listTemplate($type);
        if ($template === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $template;
    }

    /** Название типа: ключ перевода или готовый текст. */
    private function label(string $type): string
    {
        $label = (string) (EntryTypes::get($type)['label'] ?? $type);

        return preg_match('/^[a-z0-9._-]+$/i', $label) ? $this->t($label) : $label;
    }
}
