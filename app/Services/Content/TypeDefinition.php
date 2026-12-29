<?php

declare(strict_types=1);

namespace App\Services\Content;

/**
 * Имутабельное объектное представление типа записи.
 *
 * Ядро и плагины по-прежнему задают тип массивом (config/post_types.php,
 * секция `types` в манифесте) — через EntryTypes::normalizeType(). Этот класс
 * оборачивает нормализованный массив в объект с типизированными методами,
 * чтобы потребитель не ходил по «магическим ключам» вида $config['capability'].
 *
 * Вводится аддитивно: он ничего не заменяет. EntryTypes продолжает отдавать
 * массивы (все существующие вызовы и тесты работают как раньше), а новый
 * код может брать объект через EntryTypes::definition($type). Имутабельность
 * гарантирует, что один объект безопасно шарится между контроллерами и темами.
 */
final class TypeDefinition
{
    /** @param array<string, mixed> $config нормализованное описание типа */
    private function __construct(
        private readonly string $key,
        private readonly array $config,
    ) {
    }

    /** Обернуть уже нормализованный массив описания в объект.
     * @param array<string, mixed> $config */
    public static function fromArray(string $key, array $config): self
    {
        return new self($key, $config);
    }

    /** Символьное имя типа (например, `post`). */
    public function key(): string
    {
        return $this->key;
    }

    /** Локализуемая подпись типа (ключ перевода или текст). */
    public function label(): string
    {
        return (string) ($this->config['label'] ?? $this->key);
    }

    /** Публичен ли тип читателям (без учёта настройки публичности). */
    public function isPublic(): bool
    {
        return (bool) ($this->config['public'] ?? false);
    }

    /** Маршрут записи типа с плейсхолдером `{slug}` (может быть пустым). */
    public function route(): string
    {
        return (string) ($this->config['route'] ?? '');
    }

    /** Маршрут списка записей типа (если есть). */
    public function listRoute(): string
    {
        return (string) ($this->config['list_route'] ?? '');
    }

    /** Шаблон страницы записи типа. */
    public function template(): ?string
    {
        $template = $this->config['template'] ?? null;

        return is_string($template) && $template !== '' ? $template : null;
    }

    /** Шаблон списка записей типа (если есть). */
    public function listTemplate(): ?string
    {
        $template = $this->config['list_template'] ?? null;

        return is_string($template) && $template !== '' ? $template : null;
    }

    /** Право, которое нужно для управления типом в админке. */
    public function capability(): string
    {
        $capability = $this->config['capability'] ?? null;

        return is_string($capability) && $capability !== '' ? $capability : 'content.edit';
    }

    /** Раздел админки для типа (если есть). */
    public function adminUrl(): ?string
    {
        $url = $this->config['admin_url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** Настройка-переключатель публичности (может быть null). */
    public function publicFlag(): ?string
    {
        $flag = $this->config['settings_flag'] ?? null;

        return is_string($flag) && $flag !== '' ? $flag : null;
    }

    /** Участвует ли тип в ленте. */
    public function inFeed(): bool
    {
        return (bool) ($this->config['feed'] ?? false);
    }

    /** Участвует ли тип в поиске. */
    public function inSearch(): bool
    {
        return (bool) ($this->config['search'] ?? false);
    }

    /** Участвует ли тип в карте сайта. */
    public function inSitemap(): bool
    {
        return (bool) ($this->config['sitemap'] ?? false);
    }

    /** Есть ли у типа комментарии. */
    public function hasComments(): bool
    {
        return (bool) ($this->config['comments'] ?? false);
    }

    /** Нужна ли предварительная модерация записей типа. */
    public function moderation(): bool
    {
        return (bool) ($this->config['moderation'] ?? false);
    }

    /** Порядок разбора адреса (меньше — раньше). */
    public function priority(): int
    {
        return (int) ($this->config['priority'] ?? 100);
    }

    /**
     * Адрес записи типа с подставленным slug.
     *
     * @return string адрес без ведущего слеша при пустом маршруте — как
     *                в EntryTypes::url() («/» + slug).
     */
    public function urlForSlug(string $slug): string
    {
        $route = $this->route();

        if ($route === '') {
            return '/' . $slug;
        }

        return str_replace('{slug}', $slug, $route);
    }

    /** Есть ли у типа поле с именем $name. */
    public function hasField(string $name): bool
    {
        return array_key_exists($name, (array) ($this->config['fields'] ?? []));
    }

    /**
     * Необработанное сырьё описания (для совместимости с кодом, который
     * пока читает массив напрямую).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->config;
    }
}
