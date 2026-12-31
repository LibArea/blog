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
use App\Services\Pagination\Paginator;
use App\Services\Content\Shortcodes;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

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
        $viewer = $this->container->feedVisibility()->viewer();
        $condition = $this->container->feedVisibility()->condition($viewer, FeedVisibility::SCOPE_TYPE);

        [$pager, $entries] = Paginator::load(
            $page,
            $perPage,
            fn (int $limit, int $offset): array => [
                $this->container->entryQuery()->publishedByTypePage($type, $limit, $offset, $condition),
                $this->container->entryQuery()->countPublishedByType($type, $condition),
            ]
        );

        $entries = $this->container->entryContent()->decorate($entries, $viewer);
        $this->protectListing($entries, $viewer);
        PageCache::addTag(CacheTags::listingType($type));
        $title = $this->label($type);

        return $this->container->viewFinder()->render($template, [
            'title' => $title,
            'seo' => ['title' => $title],
            'type' => $type,
            'posts' => $entries,
            'pager' => $pager->toArray(),
        ]);
    }

    /** Страница одной записи типа. */
    public function show(string $slug): string
    {
        $type = $this->type();
        $template = $this->template($type);

        $entry = $this->container->entryQuery()->findPublishedByType($type, $slug);
        if ($entry === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (EntryQuery::isFallbackLocale($entry)) {
            $this->container->appRedirect()->to($this->container->entryTypes()->url($type, (string) $entry['slug'], (string) ($entry['locale'] ?? '')), 301);
        }

        $entry = $this->container->entryContent()->decorate([$entry])[0];
        PageCache::addTag(CacheTags::post((int) $entry['id']));
        $hooks = $this->container->hooks();

        $content = (new Shortcodes($hooks))->expand(
            (string) $hooks->applyFilters(Hooks::FILTER_ENTRY_CONTENT, $this->container->entryContent()->contentHtml($entry), $entry),
            $entry
        );

        $title = (string) $hooks->applyFilters(Hooks::FILTER_ENTRY_TITLE, (string) $entry['title'], $entry);

        return $this->container->viewFinder()->render($template, [
            'title' => $title,
            'seo' => [
                'title' => $title,
                'description' => (string) EntryContent::cardExcerpt($entry, null, $hooks),
            ],
            'type' => $type,
            'post' => $entry,
            'content_html' => $content,
            'fields' => $this->container->entryMeta()->all((int) $entry['id']),
        ]);
    }

    /** Тип должен быть объявлен и виден читателям. */
    private function guard(string $type): void
    {
        if (!$this->container->entryTypes()->exists($type) || !$this->container->entryTypes()->isPublic($type)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
    }

    private function template(string $type): string
    {
        $this->guard($type);
        $template = $this->container->entryTypes()->template($type);
        if ($template === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $template;
    }

    private function listTemplate(string $type): string
    {
        $this->guard($type);
        $template = $this->container->entryTypes()->listTemplate($type);
        if ($template === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $template;
    }

    /** Название типа: ключ перевода или готовый текст. */
    private function label(string $type): string
    {
        $label = (string) ($this->container->entryTypes()->get($type)['label'] ?? $type);

        return preg_match('/^[a-z0-9._-]+$/i', $label) ? $this->t($label) : $label;
    }
}
