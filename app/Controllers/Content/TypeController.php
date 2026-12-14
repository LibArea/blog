<?php

declare(strict_types=1);

namespace App\Controllers\Content;

use App\Services\Hooks\Hooks;

use App\Controllers\Concerns\Translates;
use App\Models\PostContent;
use App\Models\PostMeta;
use App\Models\PostQuery;
use App\Models\Settings;
use App\Services\Content\PostTypes;
use App\Services\Pagination\Paginator;
use App\Services\Content\Shortcodes;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * РџСѓР±Р»РёС‡РЅС‹Рµ СЃС‚СЂР°РЅРёС†С‹ С‚РёРїР° Р·Р°РїРёСЃРё, РѕР±СЉСЏРІР»РµРЅРЅРѕРіРѕ РїР»Р°РіРёРЅРѕРј.
 *
 * РџР»Р°РіРёРЅСѓ РЅРµ РЅСѓР¶РЅРѕ РїРёСЃР°С‚СЊ СЃРІРѕР№ СЂРµРЅРґРµСЂ: РєРѕРЅС‚СЂРѕР»Р»РµСЂ Р±РµСЂС‘С‚ Р°РґСЂРµСЃ, С€Р°Р±Р»РѕРЅ Рё С„Р»Р°РіРё
 * РёР· СЂРµРµСЃС‚СЂР° `PostTypes`. Р”РѕСЃС‚Р°С‚РѕС‡РЅРѕ РґРІСѓС… РјР°СЂС€СЂСѓС‚РѕРІ Рё РЅР°СЃР»РµРґРЅРёРєР° СЃ РёРјРµРЅРµРј С‚РёРїР°:
 *
 *   final class ReviewController extends TypeController
 *   {
 *       protected function type(): string { return 'review'; }
 *   }
 *
 * РЁР°Р±Р»РѕРЅ РїРѕР»СѓС‡Р°РµС‚ `post` (РёР»Рё `posts` РІ СЃРїРёСЃРєРµ), `content_html`, `fields`
 * (РІСЃРµ РјРµС‚Р°РґР°РЅРЅС‹Рµ Р·Р°РїРёСЃРё) Рё `seo`; РІ СЃРїРёСЃРєРµ РµС‰С‘ `pager`.
 */
abstract class TypeController extends Controller
{
    use Translates;

    /** РРјСЏ С‚РёРїР° РёР· РєРѕРЅС„РёРіР° РїР»Р°РіРёРЅР°. */
    abstract protected function type(): string;

    /** РЎРїРёСЃРѕРє РѕРїСѓР±Р»РёРєРѕРІР°РЅРЅС‹С… Р·Р°РїРёСЃРµР№ С‚РёРїР°. */
    public function index(): string
    {
        $type = $this->type();
        $template = $this->listTemplate($type);

        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $perPage = max(1, (int) Settings::get('site.posts_per_page', 10));

        [$pager, $posts] = Paginator::load(
            $page,
            $perPage,
            static fn (int $limit, int $offset): array => [
                PostQuery::publishedByTypePage($type, $limit, $offset),
                PostQuery::countPublishedByType($type),
            ]
        );

        $title = $this->label($type);

        return $this->container->viewFinder()->render($template, [
            'title' => $title,
            'seo' => ['title' => $title],
            'type' => $type,
            'posts' => PostContent::decorate($posts),
            'pager' => $pager->toArray(),
        ]);
    }

    /** РЎС‚СЂР°РЅРёС†Р° РѕРґРЅРѕР№ Р·Р°РїРёСЃРё С‚РёРїР°. */
    public function show(string $slug): string
    {
        $type = $this->type();
        $template = $this->template($type);

        $post = PostQuery::findPublishedByType($type, $slug);
        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $post = PostContent::decorate([$post])[0];
        $hooks = $this->container->hooks();

        $content = (new Shortcodes($hooks))->expand(
            (string) $hooks->applyFilters(Hooks::FILTER_POST_CONTENT, PostContent::contentHtml($post), $post),
            $post
        );

        $title = (string) $hooks->applyFilters(Hooks::FILTER_POST_TITLE, (string) $post['title'], $post);

        return $this->container->viewFinder()->render($template, [
            'title' => $title,
            'seo' => [
                'title' => $title,
                'description' => (string) PostContent::cardExcerpt($post),
            ],
            'type' => $type,
            'post' => $post,
            'content_html' => $content,
            'fields' => PostMeta::all((int) $post['id']),
        ]);
    }

    /** РўРёРї РґРѕР»Р¶РµРЅ Р±С‹С‚СЊ РѕР±СЉСЏРІР»РµРЅ Рё РІРёРґРµРЅ С‡РёС‚Р°С‚РµР»СЏРј. */
    private function guard(string $type): void
    {
        if (!PostTypes::exists($type) || !PostTypes::isPublic($type)) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
    }

    private function template(string $type): string
    {
        $this->guard($type);
        $template = PostTypes::template($type);
        if ($template === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $template;
    }

    private function listTemplate(string $type): string
    {
        $this->guard($type);
        $template = PostTypes::listTemplate($type);
        if ($template === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $template;
    }

    /** РќР°Р·РІР°РЅРёРµ С‚РёРїР°: РєР»СЋС‡ РїРµСЂРµРІРѕРґР° РёР»Рё РіРѕС‚РѕРІС‹Р№ С‚РµРєСЃС‚. */
    private function label(string $type): string
    {
        $label = (string) (PostTypes::get($type)['label'] ?? $type);

        return preg_match('/^[a-z0-9._-]+$/i', $label) ? $this->t($label) : $label;
    }
}

