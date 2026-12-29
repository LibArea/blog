<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Services\Comments\CommentOrder;

/**
 * Реестр типов записей: единственная точка, где ядро спрашивает
 * «что это за тип и как он себя ведёт».
 *
 * Данные — config/post_types.php. Сервис ничего не создаёт и не кэширует
 * таблицы: только читает конфиг и, если у типа есть переключатель,
 * настройку сайта.
 */
final class EntryTypes
{
    /** Типы полей типа записи. */
    public const FIELD_TYPES = ['string', 'text', 'int', 'bool', 'select'];

    /** Возможности типа, которые можно переключать в настройках. */
    public const CAPABILITIES = ['public', 'feed', 'comments', 'search', 'sitemap', 'best_answer'];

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
            // Поведение комментариев типа (раньше было зашито под question).
            'best_answer' => false,
            'notify_first_comment' => false,
            'author_email_meta' => null,
            'notify_mail_prefix' => 'comment',
            'notify_mail_subject' => null,
            'notify_mail_intro' => null,
            'notify_mail_button' => null,
            'comments_title' => null,
            'comments_empty' => null,
            'comments_reply' => null,
            'comments_submit' => null,
            'comments_sort' => 'new',
        ];

        $type['label'] = trim((string) $type['label']) !== '' ? (string) $type['label'] : $key;
        $type['priority'] = (int) $type['priority'];

        foreach (['public', 'feed', 'search', 'sitemap', 'comments', 'moderation', 'author_create', 'best_answer', 'notify_first_comment'] as $flag) {
            $type[$flag] = is_bool($type[$flag])
                ? $type[$flag]
                : filter_var($type[$flag], FILTER_VALIDATE_BOOL);
        }

        foreach (['route', 'list_route', 'template', 'list_template', 'admin_url', 'settings_flag', 'capability', 'author_email_meta', 'notify_mail_prefix', 'notify_mail_subject', 'notify_mail_intro', 'notify_mail_button', 'comments_title', 'comments_empty', 'comments_reply', 'comments_submit'] as $name) {
            if ($type[$name] !== null) {
                $type[$name] = (string) $type[$name];
            }
        }

        $type['comments_sort'] = CommentOrder::normalize($type['comments_sort']);

        return $type;
    }

    /**
     * Типы, которые обслуживает универсальная админка.
     *
     * post и page остаются на своих контроллерах; question использует
     * универсальный редактор `/admin/type/question/{id}/edit`, а его список
     * и модерация живут в `/admin/questions`; всё остальное (конфиг и
     * плагины) получает раздел `/admin/type/{type}`.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function adminTypes(): array
    {
        $builtin = ['post', 'page'];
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
     * Значение возможности типа с учётом переключателя в админке.
     *
     * Ключ настройки `types.{type}.{capability}`; если он не задан,
     * действует значение по умолчанию из `config/post_types.php`.
     */
    private static function capabilityFlag(string $type, string $capability): bool
    {
        $override = self::settingOverride($type, $capability);
        if ($override !== null) {
            return $override;
        }

        return (bool) (self::get($type)[$capability] ?? false);
    }

    /** Сохранённое в админке переопределение возможности типа или null. */
    private static function settingOverride(string $type, string $capability): ?bool
    {
        try {
            $value = \App\Repositories\SettingsLocator::get()->get('types.' . $type . '.' . $capability, null);
        } catch (\Throwable) {
            return null;
        }

        if ($value === null || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /**
     * Виден ли тип читателям: настройка `types.{type}.public`, прежний
     * settings_flag (например, `questions.public`) или значение из конфига.
     *
     * Тип без переключателя публичен всегда, как раньше `post` и `page`.
     */
    public static function isPublic(string $type): bool
    {
        $config = self::get($type);
        if ($config === null) {
            return false;
        }

        $override = self::settingOverride($type, 'public');
        if ($override !== null) {
            return $override;
        }

        $flag = $config['settings_flag'] ?? null;
        if (is_string($flag) && $flag !== '') {
            try {
                return \App\Repositories\SettingsLocator::get()->flag($flag);
            } catch (\Throwable) {
                return (bool) $config['public'];
            }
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

    /** Единый административный адрес записи по её типу. */
    public static function adminRecordUrl(string $type, int $id): string
    {
        return match ($type) {
            'post' => route('admin.entries.edit', ['id' => $id]),
            'page' => route('admin.pages.edit', ['id' => $id]),
            'question' => route('admin.questions.index'),
            default => route('admin.type.edit', ['type' => $type, 'id' => $id]),
        };
    }

    /** Участвует ли тип в ленте. */
    public static function inFeed(string $type): bool
    {
        return self::capabilityFlag($type, 'feed');
    }

    /** Участвует ли тип в поиске. */
    public static function inSearch(string $type): bool
    {
        return self::capabilityFlag($type, 'search');
    }

    /** Участвует ли тип в карте сайта. */
    public static function inSitemap(string $type): bool
    {
        return self::capabilityFlag($type, 'sitemap');
    }

    /** Есть ли у типа комментарии. */
    public static function hasComments(string $type): bool
    {
        return self::capabilityFlag($type, 'comments');
    }

    /** Можно ли у типа выбрать лучший комментарий (ответ). */
    public static function hasBestAnswer(string $type): bool
    {
        return self::capabilityFlag($type, 'best_answer');
    }

    /** Уведомлять автора о первом одобренном комментарии к записи типа. */
    public static function notifyFirstComment(string $type): bool
    {
        return (bool) (self::get($type)['notify_first_comment'] ?? false);
    }

    /** Ключ post_meta с почтой внешнего автора записи (если тип её хранит). */
    public static function authorEmailMeta(string $type): string
    {
        $meta = self::get($type)['author_email_meta'] ?? null;

        return is_string($meta) && $meta !== '' ? $meta : '';
    }

    /** Префикс ключей перевода письма о первом комментарии. */
    public static function notifyMailPrefix(string $type): string
    {
        $prefix = self::get($type)['notify_mail_prefix'] ?? null;

        return is_string($prefix) && $prefix !== '' ? $prefix : 'comment';
    }

    /** Ключ перевода заголовка блока комментариев типа. */
    public static function commentsTitleKey(string $type): string
    {
        $key = self::get($type)['comments_title'] ?? null;

        return is_string($key) && $key !== '' ? $key : 'comment.title';
    }

    /** Ключ перевода пустого списка комментариев типа. */
    public static function commentsEmptyKey(string $type): string
    {
        $key = self::get($type)['comments_empty'] ?? null;

        return is_string($key) && $key !== '' ? $key : 'comment.empty_min';
    }

    /** Ключ перевода кнопки «Ответить» у комментария типа. */
    public static function commentsReplyKey(string $type): string
    {
        $key = self::get($type)['comments_reply'] ?? null;

        return is_string($key) && $key !== '' ? $key : 'comment.reply';
    }

    /** Ключ перевода кнопки отправки формы комментария типа. */
    public static function commentsSubmitKey(string $type): string
    {
        $key = self::get($type)['comments_submit'] ?? null;

        return is_string($key) && $key !== '' ? $key : 'comment.leave';
    }

    /**
     * Порядок комментариев по умолчанию для типа: new | best.
     *
     * Переопределяется в «Настройках → Типы записей» ключом
     * `types.{type}.comments_sort`, затем берётся из конфига типа.
     */
    public static function commentsSort(string $type): string
    {
        try {
            $override = \App\Repositories\SettingsLocator::get()->get('types.' . $type . '.comments_sort', null);
            if (is_string($override) && trim($override) !== '') {
                return CommentOrder::normalize($override);
            }
        } catch (\Throwable) {
        }

        return CommentOrder::normalize(self::get($type)['comments_sort'] ?? '');
    }

    /** Ключ перевода темы письма о первом комментарии типа. */
    public static function notifyMailSubjectKey(string $type): string
    {
        return self::notifyMailKey($type, 'notify_mail_subject', 'answer_mail_subject');
    }

    /** Ключ перевода вступления письма о первом комментарии типа. */
    public static function notifyMailIntroKey(string $type): string
    {
        return self::notifyMailKey($type, 'notify_mail_intro', 'answer_mail_intro');
    }

    /** Ключ перевода кнопки письма о первом комментарии типа. */
    public static function notifyMailButtonKey(string $type): string
    {
        return self::notifyMailKey($type, 'notify_mail_button', 'answer_mail_button');
    }

    /** Явный ключ типа или ключ по префиксу `notify_mail_prefix`. */
    private static function notifyMailKey(string $type, string $field, string $suffix): string
    {
        $key = self::get($type)[$field] ?? null;
        if (is_string($key) && $key !== '') {
            return $key;
        }

        return self::notifyMailPrefix($type) . '.' . $suffix;
    }

    /**
     * Типы, попадающие в общую ленту и RSS (флаг `feed`).
     *
     * @return list<string>
     */
    public static function feedTypes(): array
    {
        $types = [];
        foreach (self::all() as $type => $config) {
            $type = (string) $type;
            if (self::isPublic($type) && self::inFeed($type)) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * Типы, у которых включены комментарии.
     *
     * @return list<string>
     */
    public static function commentableTypes(): array
    {
        $types = [];
        foreach (self::all() as $type => $config) {
            if (self::hasComments((string) $type)) {
                $types[] = (string) $type;
            }
        }

        return $types;
    }

    /**
     * SQL-условие «поле типа входит в список» с плейсхолдерами.
     *
     * @param list<string> $types
     * @return array{0: string, 1: list<string>}
     */
    public static function sqlIn(array $types, string $column = 'p.`type`'): array
    {
        $types = array_values($types);
        if ($types === []) {
            return ['1 = 0', []];
        }

        return [
            $column . ' IN (' . implode(', ', array_fill(0, count($types), '?')) . ')',
            $types,
        ];
    }

    /**
     * SQL-условие «тип участвует в ленте» (флаг feed).
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function feedSql(string $alias = 'p'): array
    {
        return self::sqlIn(self::feedTypes(), $alias . '.`type`');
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
