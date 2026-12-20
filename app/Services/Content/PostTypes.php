<?php

declare(strict_types=1);

namespace App\Services\Content;

/**
 * Реестр типов записей: единственная точка, где ядро спрашивает
 * «что это за тип и как он себя ведёт».
 *
 * Данные — config/post_types.php. Сервис ничего не создаёт и не кэширует
 * таблицы: только читает конфиг и, если у типа есть переключатель,
 * настройку сайта.
 */
final class PostTypes
{
    /** Типы полей типа записи. */
    public const FIELD_TYPES = ['string', 'text', 'int', 'bool', 'select'];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $types = null;

    /**
     * Все типы.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        if (self::$types !== null) {
            return self::$types;
        }

        $data = require dirname(__DIR__, 3) . '/config/post_types.php';
        $types = [];

        foreach (is_array($data) ? $data : [] as $key => $config) {
            if (!is_string($key) || $key === '' || !is_array($config)) {
                continue;
            }

            $types[$key] = self::normalizeType($key, $config);
        }

        // Типы плагинов добавляются после встроенных: объявить чужое имя нельзя,
        // а порядок разбора адресов задаёт priority (по умолчанию 100).
        foreach (PluginTypes::all($types) as $key => $config) {
            if (!isset($types[$key])) {
                $types[$key] = $config;
            }
        }

        return self::$types = $types;
    }

    /**
     * Привести описание типа к внутреннему виду.
     *
     * Общая точка для `config/post_types.php` и плагинов: оба источника дают
     * одинаковый набор ключей, поэтому ядро не отличает свой тип от чужого.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function normalizeType(string $key, array $config): array
    {
        $type = $config + [
            'label' => $key,
            'public' => false,
            'settings_flag' => null,
            'route' => null,
            'list_route' => null,
            'template' => null,
            'list_template' => null,
            'feed' => false,
            'search' => false,
            'sitemap' => false,
            'comments' => false,
            'moderation' => false,
            'capability' => 'content.edit',
            'author_create' => true,
            'admin_url' => null,
            'priority' => 100,
        ];

        $type['label'] = trim((string) $type['label']) !== '' ? (string) $type['label'] : $key;
        $type['priority'] = (int) $type['priority'];

        foreach (['public', 'feed', 'search', 'sitemap', 'comments', 'moderation', 'author_create'] as $flag) {
            $type[$flag] = is_bool($type[$flag])
                ? $type[$flag]
                : filter_var($type[$flag], FILTER_VALIDATE_BOOL);
        }

        foreach (['route', 'list_route', 'template', 'list_template', 'admin_url', 'settings_flag', 'capability'] as $name) {
            if ($type[$name] !== null) {
                $type[$name] = (string) $type[$name];
            }
        }

        return $type;
    }

    /**
     * Типы, которые обслуживает универсальная админка.
     *
     * Встроенные post/page/question остаются на своих контроллерах;
     * всё остальное (конфиг и плагины) получает раздел /admin/type/{type}.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function adminTypes(): array
    {
        $builtin = ['post', 'page', 'question'];
        $types = [];

        foreach (self::all() as $key => $config) {
            if (!in_array($key, $builtin, true)) {
                $types[$key] = $config;
            }
        }

        return $types;
    }
    /** @return array<string, mixed>|null */
    public static function get(string $type): ?array
    {
        return self::all()[$type] ?? null;
    }

    public static function exists(string $type): bool
    {
        return isset(self::all()[$type]);
    }

    /**
     * Виден ли тип читателям: конфиг плюс переключатель в настройках.
     *
     * Тип без переключателя публичен всегда, как раньше `post` и `page`.
     */
    public static function isPublic(string $type): bool
    {
        $config = self::get($type);
        if ($config === null) {
            return false;
        }

        $flag = $config['settings_flag'] ?? null;
        if (is_string($flag) && $flag !== '') {
            return \App\Repositories\SettingsLocator::get()->flag($flag);
        }

        return (bool) $config['public'];
    }

    /**
     * Типы, которые видит посетитель.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function publicTypes(): array
    {
        $result = [];

        foreach (self::all() as $key => $config) {
            if (self::isPublic($key)) {
                $result[$key] = $config;
            }
        }

        return $result;
    }

    /**
     * Типы с собственным адресом записи, в порядке приоритета.
     *
     * По этому списку ядро решает, какой тип отдать по адресу вида
     * `/questions/slug`: сначала `post`, затем `page`, затем остальные.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function routable(): array
    {
        $types = [];

        foreach (self::publicTypes() as $key => $config) {
            if (is_string($config['route'] ?? null) && $config['route'] !== '') {
                $types[$key] = $config;
            }
        }

        uasort($types, static fn (array $a, array $b): int => (int) $a['priority'] <=> (int) $b['priority']);

        return $types;
    }

    /** Адрес записи типа: маршрут из конфига с подставленным slug. */
    public static function url(string $type, string $slug, ?string $locale = null): string
    {
        $route = (string) (self::get($type)['route'] ?? '');

        if ($route === '') {
            $route = '/{slug}';
        }

        return \App\Services\Http\Url::content(str_replace('{slug}', $slug, $route), $locale);
    }
    /**
     * Описание полей типа: ключ = имя метаданных, значение = описание поля.
     *
     * Поддерживаемые типы полей: string, text, int, bool, select. Поле без
     * корректного типа отбрасывается: форма не должна падать из-за опечатки
     * в конфиге.
     *
     * @return array<string, array{type:string,label:string,help:string,default:mixed,options:array<string,string>}>
     */
    public static function fields(string $type): array
    {
        $raw = self::get($type)['fields'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $fields = [];

        foreach ($raw as $name => $field) {
            $name = (string) $name;

            if ($name === '' || !is_array($field)) {
                continue;
            }

            $fieldType = (string) ($field['type'] ?? 'string');
            if (!in_array($fieldType, self::FIELD_TYPES, true)) {
                continue;
            }

            $options = [];
            foreach ((array) ($field['options'] ?? []) as $key => $label) {
                $options[(string) $key] = (string) $label;
            }

            $fields[$name] = [
                'type' => $fieldType,
                'label' => (string) ($field['label'] ?? $name),
                'help' => (string) ($field['help'] ?? ''),
                'default' => $field['default'] ?? null,
                'options' => $options,
            ];
        }

        return $fields;
    }
    /** Шаблон страницы записи этого типа. */
    public static function template(string $type): ?string
    {
        $template = self::get($type)['template'] ?? null;

        return is_string($template) && $template !== '' ? $template : null;
    }

    /** Шаблон списка записей типа (если тип имеет список). */
    public static function listTemplate(string $type): ?string
    {
        $template = self::get($type)['list_template'] ?? null;

        return is_string($template) && $template !== '' ? $template : null;
    }

    /** Право, которое нужно для управления типом в админке. */
    public static function capability(string $type, string $fallback = 'content.edit'): string
    {
        $capability = self::get($type)['capability'] ?? null;

        return is_string($capability) && $capability !== '' ? $capability : $fallback;
    }

    /** Может ли автор с правом content.create создавать и вести свои записи этого типа. */
    public static function allowsAuthorCreate(string $type): bool
    {
        $config = self::get($type);

        return $config === null ? true : (bool) ($config['author_create'] ?? true);
    }

    /** Адрес раздела админки для типа. */
    public static function adminUrl(string $type): ?string
    {
        $url = self::get($type)['admin_url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** Участвует ли тип в ленте. */
    public static function inFeed(string $type): bool
    {
        return (bool) (self::get($type)['feed'] ?? false);
    }

    /** Участвует ли тип в поиске. */
    public static function inSearch(string $type): bool
    {
        return (bool) (self::get($type)['search'] ?? false);
    }

    /** Участвует ли тип в карте сайта. */
    public static function inSitemap(string $type): bool
    {
        return (bool) (self::get($type)['sitemap'] ?? false);
    }

    /** Есть ли у типа комментарии. */
    public static function hasComments(string $type): bool
    {
        return (bool) (self::get($type)['comments'] ?? false);
    }

    /** Нужна ли предварительная модерация записей типа. */
    public static function moderation(string $type): bool
    {
        return (bool) (self::get($type)['moderation'] ?? false);
    }

    /**
     * Подменить набор типов (тесты).
     *
     * @param array<string, array<string, mixed>>|null $types null — снова из конфига
     */
    public static function useTypes(?array $types): void
    {
        self::$types = $types;
    }
    /** Сбросить кэш конфига (тесты). */
    public static function forget(): void
    {
        self::$types = null;
    }

    /**
     * Объектное представление типа записи (аддитивная прослойка).
     *
     * Не меняет существующий массивный API: сам тип по-прежнему задаётся
     * массивом и отдаётся массивом (all()/get()). Новый код может получать
     * типизированный объект вместо чтения «магических ключей».
     *
     * @param array<string, mixed> $config нормализованное описание типа
     */
    public static function fromArray(string $type, array $config): TypeDefinition
    {
        return TypeDefinition::fromArray($type, $config);
    }

    /**
     * Объектное представление одного типа; null — тип не существует.
     */
    public static function definition(string $type): ?TypeDefinition
    {
        $config = self::get($type);

        return $config === null ? null : TypeDefinition::fromArray($type, $config);
    }

    /**
     * Объектные представления всех известных типов.
     *
     * @return array<string, TypeDefinition>
     */
    public static function definitions(): array
    {
        $definitions = [];

        foreach (self::all() as $key => $config) {
            $definitions[$key] = TypeDefinition::fromArray($key, $config);
        }

        return $definitions;
    }
}
