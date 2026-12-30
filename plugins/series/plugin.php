<?php

declare(strict_types=1);

namespace Plugins\Series;

use App\Services\Hooks\Hooks;
use App\Bootstrap\BaseContainer;
use App\Services\Auth\AuthService;
use App\Services\Plugins\AbstractPlugin;
use App\Services\Plugins\PluginAssets;
use App\Services\Plugins\PluginText;
use Hleb\Static\Request;

/**
 * Серия статей: запись знает, к какому циклу относится и какая она по счёту.
 *
 * Серия хранится отдельной сущностью (`series`), связь с записью и номер
 * части — в `post_series`; старые ключи post_meta переносятся миграцией.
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
        $this->addAction(Hooks::ADMIN_ENTRY_EDIT_BOX, $this->fieldsBox(...));
        $this->addAction('frontend_posts.form.fields', $this->frontendFields(...));
        $this->addAction(Hooks::ENTRY_SAVED, $this->save(...));
        $this->addAction(Hooks::ENTRY_CONTENT_AFTER, $this->afterContent(...));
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
     * Карточка полей в форме редактирования записи в админке.
     *
     * @param array<string, mixed>|null $post
     */
    public function fieldsBox(?array $post): void
    {
        $postId = (int) ($post['id'] ?? 0);

        echo BaseContainer::instance()->viewFinder()->render('@plugin-series/fields', $this->fieldData($postId));
    }

    /**
     * Карточка полей в форме публикации с фронта (/publish).
     *
     * @param mixed $context контекст хука, ожидается entry_id
     */
    public function frontendFields(mixed $context = null): void
    {
        $postId = is_array($context)
            ? (int) ($context['entry_id'] ?? $context['post_id'] ?? 0)
            : 0;

        echo BaseContainer::instance()->viewFinder()->render('@plugin-series/fields-publish', $this->fieldData($postId));
    }

    /**
     * Данные для шаблона полей: текущая серия записи и доступные пользователю серии.
     *
     * При повторном показе формы после ошибки предпочитаем введённые значения.
     *
     * @return array{title:string,slug:string,order:int,existing_series:list<array{id:int,slug:string,title:string,owner_id:int,count:int}>}
     */
    private function fieldData(int $postId): array
    {
        $title = '';
        $slug = '';
        $order = 0;

        if (Request::post('series_title')->value() !== null) {
            $title = trim((string) Request::post('series_title')->asString(''));
            $slug = trim((string) Request::post('series_slug')->asString(''));
            $order = Request::post('series_order')->asInt(0);
        } elseif ($postId > 0) {
            $current = SeriesService::forPost($postId);
            if ($current !== null) {
                $title = $current['title'];
                $slug = $current['slug'];
                $order = $current['position'];
            }
        }

        $userId = AuthService::currentId() ?? 0;
        $existing = $userId > 0
            ? SeriesService::listForUser($userId, SeriesService::canManageAll($userId, AuthService::current()))
            : [];

        return [
            'title' => $title,
            'slug' => $slug,
            'order' => $order,
            'existing_series' => $existing,
        ];
    }

    /**
     * Сохранить поля серии после сохранения записи.
     *
     * Пустое название серии убирает запись из цикла. Формы без полей серии
     * (например, старые клиенты) не сбрасывают привязку: отсутствие поля —
     * не очистка.
     *
     * @param array<string, mixed> $data
     */
    public function save(int $postId, array $data, bool $isNew): void
    {
        if (Request::post('series_title')->value() === null) {
            return;
        }

        $userId = AuthService::currentId() ?? 0;
        if ($userId < 1) {
            return;
        }

        SeriesService::saveForPost(
            $postId,
            $userId,
            AuthService::current(),
            trim((string) Request::post('series_title')->asString('')),
            trim((string) Request::post('series_slug')->asString('')),
            Request::post('series_order')->asInt(0)
        );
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

        $current = SeriesService::forPost($id);
        if ($current === null || $current['slug'] === '') {
            return '';
        }

        $parts = SeriesService::parts($current['slug']);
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
        $title = $current['title'];

        return BaseContainer::instance()->viewFinder()->render('@plugin-series/block', [
            'title' => $title !== '' ? $title : $current['slug'],
            'slug' => $current['slug'],
            'parts' => $parts,
            'current_id' => $id,
            'order' => (int) ($parts[$position]['series_order'] ?? $current['position']),
            'total' => $total,
            'prev' => $position > 0 ? $parts[$position - 1] : null,
            'next' => $position < $total - 1 ? $parts[$position + 1] : null,
            'labels' => [
                'heading' => (string) $settings->get('heading', PluginText::translate($this->slug(), 'plugin.series.defaults_heading')),
                'part' => $this->partLabel(
                    (string) $settings->get('part', PluginText::translate($this->slug(), 'plugin.series.defaults_part')),
                    (int) ($parts[$position]['series_order'] ?? $current['position']),
                    $total
                ),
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
        return SeriesService::parts($slug);
    }

    /** Название серии по slug. */
    public static function seriesTitle(string $slug): string
    {
        return SeriesService::title($slug);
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
