<?php

declare(strict_types=1);

namespace Plugins\Series;

use App\Services\Hooks\Hooks;
use App\Bootstrap\BaseContainer;
use App\Models\Post;
use App\Models\PostMeta;
use App\Models\PostQuery;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginAssets;
use App\Services\Plugins\PluginText;
use Hleb\Static\Request;

/**
 * Серия статей: запись знает, к какому циклу относится и какая она по счёту.
 *
 * Поля хранятся в post_meta тремя ключами — так выборку «все части серии»
 * можно сделать обычным SQL по meta_value, без разбора JSON.
 */
final class Plugin extends AbstractPlugin
{
    public const META_SLUG = 'series_slug';

    public const META_TITLE = 'series_title';

    public const META_ORDER = 'series_order';

    /** Меньше двух частей — не серия, блок не показываем. */
    public const MIN_PARTS = 2;

    public function register(): void
    {
        $this->addAction(Hooks::HEAD_END, $this->styles(...));
        $this->addAction(Hooks::ADMIN_POST_EDIT_BOX, $this->fieldsBox(...));
        $this->addAction(Hooks::POST_SAVED, $this->save(...));
        $this->addAction(Hooks::POST_CONTENT_AFTER, $this->afterContent(...));
        $this->addFilter('shortcode.series', $this->shortcode(...));
    }

    /** Подключение стилей плагина из его assets. */
    public function styles(): void
    {
        $slug = $this->slug();
        if ($slug === '') {
            return;
        }

        $url = PluginAssets::url($slug, 'series.css', $this->meta);
        if ($url !== '') {
            echo '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        }
    }

    /**
     * Карточка полей в форме записи.
     *
     * @param array<string, mixed>|null $post
     */
    public function fieldsBox(?array $post): void
    {
        $id = (int) ($post['id'] ?? 0);

        echo BaseContainer::instance()->viewFinder()->render('@plugin-series/fields', [
            'title' => $id > 0 ? (string) PostMeta::get($id, self::META_TITLE, '') : '',
            'slug' => $id > 0 ? (string) PostMeta::get($id, self::META_SLUG, '') : '',
            'order' => $id > 0 ? (int) PostMeta::get($id, self::META_ORDER, 0) : 0,
        ]);
    }

    /**
     * Сохранить поля серии после сохранения записи.
     *
     * Пустое название серии убирает запись из цикла: метаданные удаляются.
     *
     * @param array<string, mixed> $data
     */
    public function save(int $postId, array $data, bool $isNew): void
    {
        // Формы без полей серии (например, публикация с фронта) не должны
        // сбрасывать привязку записи к серии: отсутствие поля — не очистка.
        if (Request::post('series_title')->value() === null) {
            return;
        }

        $title = trim((string) Request::post('series_title')->asString(''));
        $slugInput = trim((string) Request::post('series_slug')->asString(''));
        $order = Request::post('series_order')->asInt(0);

        if ($title === '') {
            PostMeta::delete($postId, self::META_SLUG);
            PostMeta::delete($postId, self::META_TITLE);
            PostMeta::delete($postId, self::META_ORDER);

            return;
        }

        PostMeta::set($postId, self::META_TITLE, $title);
        PostMeta::set($postId, self::META_SLUG, Post::makeSlug($slugInput !== '' ? $slugInput : $title));
        PostMeta::set($postId, self::META_ORDER, max(1, $order));
    }

    /**
     * Блок в конце записи.
     *
     * @param array<string, mixed>|null $post
     */
    public function afterContent(?array $post): void
    {
        if ($post === null) {
            return;
        }

        echo $this->blockHtml($post);
    }

    /**
     * Шорткод [series]: тот же блок в любом месте текста.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $context
     */
    public function shortcode(mixed $value, array $attributes, array $context): ?string
    {
        $post = isset($context['id']) ? $context : [];
        if ($post === []) {
            return null;
        }

        return $this->blockHtml($post) ?: null;
    }

    /**
     * HTML блока или пустая строка, если записи нет в серии.
     *
     * @param array<string, mixed> $post
     */
    public function blockHtml(array $post): string
    {
        $id = (int) ($post['id'] ?? 0);
        if ($id < 1) {
            return '';
        }

        $slug = (string) PostMeta::get($id, self::META_SLUG, '');
        if ($slug === '') {
            return '';
        }

        $parts = self::parts($slug);
        if (count($parts) < self::MIN_PARTS) {
            return '';
        }

        $total = count($parts);
        $position = 0;
        foreach ($parts as $index => $part) {
            if ((int) ($part['id'] ?? 0) === $id) {
                $position = $index;
                break;
            }
        }

        $settings = $this->settings();
        $title = (string) PostMeta::get($id, self::META_TITLE, '');

        return BaseContainer::instance()->viewFinder()->render('@plugin-series/block', [
            'title' => $title !== '' ? $title : $slug,
            'slug' => $slug,
            'parts' => $parts,
            'current_id' => $id,
            'order' => (int) ($parts[$position]['series_order'] ?? 0),
            'total' => $total,
            'prev' => $position > 0 ? $parts[$position - 1] : null,
            'next' => $position < $total - 1 ? $parts[$position + 1] : null,
            'labels' => [
                'heading' => (string) $settings->get('heading', PluginText::translate($this->slug(), 'plugin.series.defaults_heading')),
                'part' => $this->partLabel((string) $settings->get('part', PluginText::translate($this->slug(), 'plugin.series.defaults_part')), (int) ($parts[$position]['series_order'] ?? 0), $total),
                'prev' => (string) $settings->get('prev', PluginText::translate($this->slug(), 'plugin.series.defaults_prev')),
                'next' => (string) $settings->get('next', PluginText::translate($this->slug(), 'plugin.series.defaults_next')),
            ],
        ]);
    }

    /**
     * Части серии в порядке номеров, только опубликованные.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function parts(string $slug): array
    {
        $ids = PostMeta::findIds(self::META_SLUG, $slug);
        if ($ids === []) {
            return [];
        }

        $posts = PostQuery::publishedByIds($ids);
        if ($posts === []) {
            return [];
        }

        $meta = PostMeta::forPosts(array_map(static fn (array $p): int => (int) $p['id'], $posts));

        foreach ($posts as &$post) {
            $post['series_order'] = (int) ($meta[(int) $post['id']][self::META_ORDER] ?? 0);
        }
        unset($post);

        usort($posts, static function (array $a, array $b): int {
            return [$a['series_order'], (string) $a['published_at']] <=> [$b['series_order'], (string) $b['published_at']];
        });

        return $posts;
    }

    /** Название серии по любой её части. */
    public static function seriesTitle(string $slug): string
    {
        foreach (self::parts($slug) as $part) {
            $title = (string) PostMeta::get((int) $part['id'], self::META_TITLE, '');
            if ($title !== '') {
                return $title;
            }
        }

        return $slug;
    }

    /** Подпись «Часть N из M» с подстановкой значений из настроек. */
    private function partLabel(string $template, int $order, int $total): string
    {
        return strtr($template, [
            '{order}' => (string) $order,
            '{total}' => (string) $total,
            '{title}' => '',
        ]);
    }
}
