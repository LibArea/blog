<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\HlebRequestAdapter;
use App\Models\Reaction;
use App\Services\Admin\SettingsService;
use App\Services\Admin\SettingsTabs;
use App\Services\Cache\PageCache;
use App\Services\Hooks\Hooks;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\Locales;
use App\Services\OAuth\OAuthRegistry;
use App\Services\OAuth\OAuthService;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Seo\IndexNow;
use Hleb\Base\Controller;

/**
 * Админка: страница настроек сайта, их сохранение и тест почты.
 * SEO-действия вынесены в SeoIndexingController.
 */
final class SettingsController extends Controller
{
    use AdminHelpers;

    /** Настройки сайта. */
    public function settingsPage(): string
    {
        // Оформление переехало на отдельную страницу.
        if ((string) ($this->request()->get('tab')?->asString() ?: '') === 'captcha') {
            $this->container->appRedirect()->to(route('admin.settings.index') . '?tab=antispam');
        }

        if ((string) ($this->request()->get('tab')?->asString() ?: '') === 'design') {
            $this->container->appRedirect()->to(route('admin.themes.index') . '#design');
        }

        $settings = $this->container->typedSettings();
        $tab = SettingsTabs::normalize((string) ($this->request()->get('tab')?->asString() ?: ''));
        $values = $settings->withDefaults();
        $indexnowKey = trim((string) ($values['seo.indexnow_key'] ?? ''));
        $indexnowKeyUrl = IndexNow::validKey($indexnowKey) ? IndexNow::keyFileUrl($indexnowKey) : '';

        $oauthProviders = [];
        foreach (OAuthRegistry::all() as $provider) {
            $fields = [];
            foreach ($provider->settings() as $name => $field) {
                $fields[] = [
                    'name' => $name,
                    'type' => $field['type'],
                    'label' => $this->t($field['label']),
                    'help' => $field['help'] !== '' ? $this->t($field['help']) : '',
                    'placeholder' => $field['placeholder'],
                    'value' => (string) $settings->get($field['key'], $field['default']),
                ];
            }
            $oauthProviders[] = [
                'id' => $provider->id(),
                'label' => $this->t($provider->label()),
                'callback' => OAuthService::redirectUri($provider->id()),
                'fields' => $fields,
            ];
        }

        $typeSettings = [];
        foreach ($this->container->entryTypes()->all() as $type => $config) {
            $type = (string) $type;
            $typeSettings[] = [
                'key' => $type,
                'label' => $this->t((string) ($config['label'] ?? ('type.' . $type))),
                'flags' => [
                    'public' => $this->container->entryTypes()->isPublic($type),
                    'feed' => $this->container->entryTypes()->inFeed($type),
                    'comments' => $this->container->entryTypes()->hasComments($type),
                    'search' => $this->container->entryTypes()->inSearch($type),
                    'sitemap' => $this->container->entryTypes()->inSitemap($type),
                    'best_answer' => $this->container->entryTypes()->hasBestAnswer($type),
                ],
                'commentsSort' => $this->container->entryTypes()->commentsSort($type),
            ];
        }

        return $this->adminRender('admin/settings/index', [
            'title' => $this->t('settings.title'),
            'active' => 'settings',
            'csrf' => Csrf::token(),
            'values' => $values,
            'typeSettings' => $typeSettings,
            'indexnowKeyUrl' => $indexnowKeyUrl,
            'languages' => Locales::options(),
            'contentLocales' => ContentI18n::contentLocales(),
            'contentDefaultLocale' => ContentI18n::defaultLocale(),
            'contentLocaleCounts' => $this->contentLocaleCounts(),
            'tab' => $tab,
            'tabLabel' => $this->t(SettingsTabs::labelKey($tab)),
            'settingsGroups' => $this->settingsGroups(),
            'hashIsSet' => (string) $settings->get('site.access_password_hash', '') !== '',
            'oauthProviders' => $oauthProviders,
            'reactionKinds' => Reaction::KINDS,
            'publishedPages' => $this->container->legalPages()->publishedPages(),
            'privacyPage' => $this->container->legalPages()->privacyPage(),
            'legalNeedsPolicy' => $this->container->legalPages()->needsPolicy(),
            'analyticsNeedsPolicy' => $this->container->legalPages()->analyticsNeedsPolicy(),
            'captchaNeedsPolicy' => $this->container->legalPages()->captchaNeedsPolicy(),
            'authRoles' => [
                ['key' => 'admin', 'name' => $this->t('role.admin')],
                ['key' => 'moderator', 'name' => $this->t('role.moderator')],
                ['key' => 'user', 'name' => $this->t('role.user')],
            ],
        ]);
    }

    /**
     * Количество материалов по каждому языку контента.
     *
     * @return array<string, array{posts:int, pages:int, categories:int, tags:int, total:int}>
     */
    private function contentLocaleCounts(): array
    {
        $posts = $this->container->entryAdminQuery()->activeCountsByLocale();
        $terms = $this->container->taxonomy()->activeCountsByLocale();
        $locales = array_unique(array_merge(array_keys($posts), array_keys($terms), ContentI18n::contentLocales()));
        $result = [];
        foreach ($locales as $locale) {
            $postCounts = $posts[$locale] ?? ['posts' => 0, 'pages' => 0, 'total' => 0];
            $termCounts = $terms[$locale] ?? ['categories' => 0, 'tags' => 0, 'total' => 0];
            $result[$locale] = [
                'posts' => $postCounts['posts'],
                'pages' => $postCounts['pages'],
                'categories' => $termCounts['categories'],
                'tags' => $termCounts['tags'],
                'total' => $postCounts['total'] + $termCounts['total'],
            ];
        }

        return $result;
    }

    /**
     * Группы вкладок с переведёнными подписями для бокового меню настроек.
     *
     * @return list<array{key:string, label:string, tabs:list<array{key:string, label:string}>}>
     */
    private function settingsGroups(): array
    {
        $groups = [];

        foreach (SettingsTabs::grouped() as $group) {
            $tabs = [];
            foreach ($group['tabs'] as $tab) {
                $tabs[] = ['key' => $tab['key'], 'label' => $this->t($tab['label'])];
            }
            $groups[] = [
                'key' => $group['key'],
                'label' => $this->t($group['label']),
                'tabs' => $tabs,
            ];
        }

        return $groups;
    }

    /** Допустимый раздел настроек (для возврата на ту же вкладку). */
    private static function isTab(string $tab): bool
    {
        return SettingsTabs::has($tab);
    }

    /** Сохранить настройки выбранного раздела (POST). */
    public function saveSettings(): void
    {
        $requestedTab = trim((string) $this->request()->post('section')->asString());
        if ($requestedTab === 'captcha') {
            $requestedTab = 'antispam';
        }
        $initialBack = route('admin.settings.index') . (self::isTab($requestedTab) ? '?tab=' . $requestedTab : '');

        $result = $this->container->settingsService(
            new HlebRequestAdapter($this->request()),
            fn (string $key, array $params = []): string => $this->t($key, $params)
        )->collect();

        $back = route('admin.settings.index') . (self::isTab((string) $result['section']) ? '?tab=' . $result['section'] : '');

        if ($result['status'] === 'error') {
            $this->container->appSession()->setFlash('admin_error', (string) $result['error']);
            $this->container->appRedirect()->to($back);
        }

        $this->container->typedSettings()->setMany($result['values']);

        // Счётчики аналитики меняют HTML и CSP — старые страницы не должны
        // отдаваться до истечения TTL.
        if (in_array($result['section'], ['analytics', 'access', 'languages', 'seo', 'types', 'questions'], true)) {
            PageCache::flush();
        }

        if ($result['section'] === 'languages') {
            ContentI18n::refreshRoutesCache();
        }

        $this->container->auditService()->log('settings.save', 'settings', null, ['section' => $result['section']]);
        $this->container->hooks()->doAction(Hooks::SETTINGS_SAVED, $result['values'], $result['section']);
        $this->container->appSession()->setFlash('admin', $this->t('admin.settings_saved'));
        $this->container->appRedirect()->to($back);
    }

    /** Проверка почты: отправить тестовое письмо на указанный адрес. */
    public function mailTest(): void
    {
        $to = trim((string) $this->request()->post('email')->asString());
        if ($to === '') {
            $to = $this->container->typedSettings()->value('mail.notify_email');
        }

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.invalid_test_email'));
            $this->container->appRedirect()->to(route('admin.settings.index') . '?tab=mail');
        }

        $mailer = $this->container->mailer();
        if (!$mailer->configured()) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.mail_not_configured'));
            $this->container->appRedirect()->to(route('admin.settings.index') . '?tab=mail');
        }

        $ok = $mailer->send(
            $to,
            $this->t('admin.mail_test_subject'),
            $this->t('admin.mail_test_body', ['site' => htmlspecialchars($this->container->typedSettings()->value('site.name'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')])
        );

        $this->container->appSession()->setFlash(
            $ok ? 'admin' : 'admin_error',
            $ok ? $this->t('admin.mail_test_sent', ['email' => $to]) : $this->t('admin.mail_test_failed')
        );

        $this->container->appRedirect()->to(route('admin.settings.index') . '?tab=mail');
    }
}
