<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Bootstrap\BaseContainer;
use App\Models\UserMeta;

/**
 * Дополнительные поля профиля.
 *
 * Схема полей (ключ, подпись, тип, варианты, обязательность, публичность)
 * хранится в настройке `profile.fields` и редактируется в админке.
 * Значения — в таблице `user_meta`.
 */
final class ProfileFields
{
    public const SETTINGS_KEY = 'profile.fields';

    public const MAX_FIELDS = 20;

    public const TYPES = ['text', 'textarea', 'url', 'date', 'select'];

    /**
     * Колонки таблицы `users`. Ключ дополнительного поля не должен с ними
     * совпадать — иначе непонятно, какое значение имеется в виду.
     */
    public const RESERVED = [
        'id', 'username', 'email', 'about', 'donate_url', 'password', 'role', 'is_active',
        'notify_replies', 'notify_activity', 'show_author_page', 'avatar_id',
        'email_verified_at', 'email_verify_hash', 'privacy_accepted_at',
        'privacy_accepted_ip', 'created_at', 'updated_at', 'last_login_at',
        'last_login_ip', 'registered_via', 'totp_enabled', 'deleted_at',
        'totp_secret', 'totp_recovery', 'totp_last_step',
    ];

    /**
     * Уже существующие поля профиля — для справки в админке.
     *
     * @return list<array{key:string,labelKey:string,whereKey:string}>
     */
    public static function builtinFields(): array
    {
        return [
            ['key' => 'username', 'labelKey' => 'auth.username', 'whereKey' => 'admin.profile_builtin_account'],
            ['key' => 'email', 'labelKey' => 'auth.email', 'whereKey' => 'admin.profile_builtin_account'],
            ['key' => 'about', 'labelKey' => 'auth.about_label', 'whereKey' => 'admin.profile_builtin_account'],
            ['key' => 'donate_url', 'labelKey' => 'auth.donate_url_label', 'whereKey' => 'admin.profile_builtin_account'],
            ['key' => 'avatar_id', 'labelKey' => 'auth.avatar_title', 'whereKey' => 'admin.profile_builtin_account'],
            ['key' => 'show_author_page', 'labelKey' => 'auth.author_page_title', 'whereKey' => 'admin.profile_builtin_account'],
            ['key' => 'notify_replies', 'labelKey' => 'auth.notify_replies', 'whereKey' => 'admin.profile_builtin_account'],
            ['key' => 'notify_activity', 'labelKey' => 'auth.notify_activity', 'whereKey' => 'admin.profile_builtin_account'],
            ['key' => 'role', 'labelKey' => 'admin.th_role', 'whereKey' => 'admin.profile_builtin_system'],
            ['key' => 'email_verified_at', 'labelKey' => 'admin.profile_builtin_verified', 'whereKey' => 'admin.profile_builtin_system'],
            ['key' => 'created_at', 'labelKey' => 'admin.profile_builtin_created', 'whereKey' => 'admin.profile_builtin_system'],
            ['key' => 'last_login_at', 'labelKey' => 'admin.profile_builtin_last_login', 'whereKey' => 'admin.profile_builtin_system'],
        ];
    }

    public static function isReserved(string $key): bool
    {
        return in_array(strtolower($key), self::RESERVED, true);
    }
    /** @var array<string, int> допустимая длина значения по типу */
    private const MAX_LENGTH = [
        'text' => 500,
        'textarea' => 5000,
        'url' => 500,
        'date' => 10,
        'select' => 200,
    ];

    /** @return array<string, array{key:string,label:string,type:string,options:list<string>,required:bool,public:bool}> */
    public static function schema(): array
    {
        $raw = (string) \App\Repositories\SettingsLocator::get()->get(self::SETTINGS_KEY, '');
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? self::normalize($decoded) : [];
    }

    /**
     * Нормализовать схему: отбросить некорректные записи и дубли ключей.
     *
     * @param array<int, mixed> $rows
     * @return array<string, array{key:string,label:string,type:string,options:list<string>,required:bool,public:bool}>
     */
    public static function normalize(array $rows): array
    {
        $fields = [];

        foreach (array_slice($rows, 0, self::MAX_FIELDS) as $row) {
            $field = self::normalizeField($row);
            if ($field === null || isset($fields[$field['key']])) {
                continue;
            }
            $fields[$field['key']] = $field;
        }

        return $fields;
    }

    /** @return array{key:string,label:string,type:string,options:list<string>,required:bool,public:bool}|null */
    public static function normalizeField(mixed $row): ?array
    {
        if (!is_array($row)) {
            return null;
        }

        $key = strtolower(trim((string) ($row['key'] ?? '')));
        if (!UserMeta::isValidKey($key)) {
            return null;
        }

        $label = trim((string) ($row['label'] ?? ''));
        if ($label === '') {
            return null;
        }

        $type = (string) ($row['type'] ?? 'text');
        if (!in_array($type, self::TYPES, true)) {
            $type = 'text';
        }

        $options = [];
        foreach ((array) ($row['options'] ?? []) as $option) {
            if (is_string($option)) {
                $option = trim($option);
                if ($option !== '') {
                    $options[] = mb_substr($option, 0, 100);
                }
            }
        }
        $options = array_values(array_unique($options));

        // Список без вариантов и выбор «select» без них бессмысленны.
        if ($type === 'select' && $options === []) {
            return null;
        }

        return [
            'key' => $key,
            'label' => mb_substr($label, 0, 100),
            'type' => $type,
            'options' => $options,
            'required' => !empty($row['required']),
            'public' => !empty($row['public']),
        ];
    }

    /**
     * Добавить или обновить поле схемы.
     *
     * @param array<string, mixed> $input
     * @return string '' при успехе или ключ ошибки
     */
    public static function upsert(array $input): string
    {
        $field = self::normalizeField($input);
        if ($field === null) {
            return 'admin.profile_field_bad';
        }

        if (self::isReserved($field['key'])) {
            return 'admin.profile_field_reserved';
        }

        $fields = self::schema();
        $isNew = !isset($fields[$field['key']]);

        if ($isNew && count($fields) >= self::MAX_FIELDS) {
            return 'admin.profile_field_limit';
        }

        $fields[$field['key']] = $field;
        self::store($fields);

        return '';
    }

    public static function remove(string $key): void
    {
        $fields = self::schema();
        if (!isset($fields[$key])) {
            return;
        }

        unset($fields[$key]);
        self::store($fields);

        // Значения удалённого поля больше не нужны.
        BaseContainer::instance()->userMeta()->deleteWhereKey($key);
    }

    /** @param array<string, array<string, mixed>> $fields */
    private static function store(array $fields): void
    {
        \App\Repositories\SettingsLocator::get()->set(
            self::SETTINGS_KEY,
            json_encode(array_values($fields), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]'
        );
    }

    /** @return array<string, string> ключ => значение */
    public static function values(int $userId): array
    {
        $values = BaseContainer::instance()->userMeta()->all($userId);
        $result = [];

        foreach (self::schema() as $key => $field) {
            $result[$key] = (string) ($values[$key] ?? '');
        }

        return $result;
    }

    /**
     * Поля для формы: подписи, типы и текущие значения.
     *
     * @return list<array{key:string,label:string,type:string,options:list<string>,required:bool,value:string}>
     */
    public static function formFields(int $userId): array
    {
        $values = self::values($userId);
        $fields = [];

        foreach (self::schema() as $key => $field) {
            $fields[] = [
                'key' => $field['key'],
                'label' => $field['label'],
                'type' => $field['type'],
                'options' => $field['options'],
                'required' => $field['required'],
                'value' => $values[$key] ?? '',
            ];
        }

        return $fields;
    }

    /**
     * Публичные поля для страницы автора (непустые).
     *
     * @return list<array{label:string,type:string,value:string}>
     */
    public static function publicFields(int $userId): array
    {
        $values = self::values($userId);
        $fields = [];

        foreach (self::schema() as $key => $field) {
            if (!$field['public']) {
                continue;
            }
            $value = trim($values[$key] ?? '');
            if ($value === '') {
                continue;
            }
            $fields[] = ['label' => $field['label'], 'type' => $field['type'], 'value' => $value];
        }

        return $fields;
    }

    /**
     * Проверка значений формы.
     *
     * @param array<string, mixed> $input
     * @return array<string, string> ключ поля => ключ ошибки
     */
    public static function validate(array $input): array
    {
        return self::validateValues(self::schema(), $input);
    }

    /**
     * Проверка значений по явной схеме (без обращения к настройкам).
     *
     * @param array<string, array<string, mixed>> $schema
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public static function validateValues(array $schema, array $input): array
    {
        $errors = [];

        foreach ($schema as $key => $field) {
            $value = trim((string) ($input[$key] ?? ''));

            if ($value === '') {
                if ($field['required']) {
                    $errors[$key] = 'profile.error_required';
                }
                continue;
            }

            if (mb_strlen($value) > self::MAX_LENGTH[$field['type']]) {
                $errors[$key] = 'profile.error_too_long';
                continue;
            }

            if ($field['type'] === 'url') {
                $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
                if (!in_array($scheme, ['http', 'https'], true)
                    || filter_var($value, FILTER_VALIDATE_URL) === false
                ) {
                    $errors[$key] = 'profile.error_url';
                }
                continue;
            }

            if ($field['type'] === 'date' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1) {
                if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    $errors[$key] = 'profile.error_date';
                }
                continue;
            }

            if ($field['type'] === 'date') {
                $errors[$key] = 'profile.error_date';
                continue;
            }

            if ($field['type'] === 'select' && !in_array($value, $field['options'], true)) {
                $errors[$key] = 'profile.error_choice';
            }
        }

        return $errors;
    }

    /**
     * Сохранить значения формы (после validate()).
     *
     * @param array<string, mixed> $input
     */
    public static function save(int $userId, array $input): void
    {
        foreach (self::schema() as $key => $field) {
            $value = trim((string) ($input[$key] ?? ''));
            BaseContainer::instance()->userMeta()->set($userId, $key, $value === '' ? null : $value);
        }
    }
}
