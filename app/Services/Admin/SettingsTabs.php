<?php

declare(strict_types=1);

namespace App\Services\Admin;

/**
 * Единый реестр разделов настроек: ключ вкладки, подпись и группа меню.
 *
 * Используется контроллером, сервисом сохранения и шаблоном, чтобы список
 * вкладок не дублировался в нескольких местах.
 */
final class SettingsTabs
{
    public const DEFAULT_TAB = 'site';

    /**
     * @var array<string, array{label:string, tabs:array<string, string>}>
     */
    private const GROUPS = [
        'site' => [
            'label' => 'settings.group_site',
            'tabs' => [
                'site' => 'settings.tab_site',
                'types' => 'settings.tab_types',
                'languages' => 'settings.tab_languages',
                'media' => 'settings.tab_media',
            ],
        ],
        'communication' => [
            'label' => 'settings.group_communication',
            'tabs' => [
                'comments' => 'settings.tab_comments',
                'questions' => 'settings.tab_questions',
                'reactions' => 'settings.tab_reactions',
                'antispam' => 'settings.tab_antispam',
            ],
        ],
        'promotion' => [
            'label' => 'settings.group_promotion',
            'tabs' => [
                'seo' => 'settings.tab_seo',
                'analytics' => 'settings.tab_analytics',
            ],
        ],
        'integrations' => [
            'label' => 'settings.group_integrations',
            'tabs' => [
                'mail' => 'settings.tab_mail',
                'webmention' => 'settings.tab_webmention',
                'plugins' => 'settings.tab_plugins',
            ],
        ],
        'system' => [
            'label' => 'settings.group_system',
            'tabs' => [
                'access' => 'settings.tab_access',
                'auth' => 'settings.tab_auth',
                'oauth' => 'settings.tab_oauth',
                'backup' => 'settings.tab_backup',
                'service' => 'settings.tab_service',
            ],
        ],
    ];

    /** @return list<string> */
    public static function all(): array
    {
        $tabs = [];
        foreach (self::GROUPS as $group) {
            foreach (array_keys($group['tabs']) as $tab) {
                $tabs[] = $tab;
            }
        }

        return $tabs;
    }

    public static function has(string $tab): bool
    {
        return in_array($tab, self::all(), true);
    }

    public static function normalize(string $tab): string
    {
        $tab = trim($tab);

        return self::has($tab) ? $tab : self::DEFAULT_TAB;
    }

    /** Ключ перевода подписи вкладки. */
    public static function labelKey(string $tab): string
    {
        foreach (self::GROUPS as $group) {
            if (isset($group['tabs'][$tab])) {
                return $group['tabs'][$tab];
            }
        }

        return 'settings.tab_' . self::DEFAULT_TAB;
    }

    /**
     * Группы с ключами вкладок и ключами переводов.
     *
     * @return list<array{key:string, label:string, tabs:list<array{key:string, label:string}>}>
     */
    public static function grouped(): array
    {
        $result = [];

        foreach (self::GROUPS as $key => $group) {
            $tabs = [];
            foreach ($group['tabs'] as $tab => $label) {
                $tabs[] = ['key' => $tab, 'label' => $label];
            }
            $result[] = [
                'key' => $key,
                'label' => $group['label'],
                'tabs' => $tabs,
            ];
        }

        return $result;
    }
}
