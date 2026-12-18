<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Services\Hooks\Hooks;
use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\HlebRequestAdapter;
use App\Models\Reaction;
use App\Models\Settings;
use App\Services\Admin\LegalPages;
use App\Services\Admin\SettingsService;
use App\Services\Admin\SettingsTabs;
use App\Services\Cache\PageCache;
use App\Services\Http\Url;
use App\Services\OAuth\OAuthRegistry;
use App\Services\OAuth\OAuthService;
use App\Services\Seo\IndexNow;
use App\Services\Seo\YandexWebmaster;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: настройки сайта и тест почты.
 */
final class SettingsController extends Controller
{
    use AdminHelpers;

    /**
     * Настройки сайта.
     */
    public function settingsPage(): string
    {
        // Оформление переехало на отдельную страницу.
        if ((string) ($this->request()->get('tab')?->asString() ?: '') === 'captcha') {
            Redirect::to('/admin/settings?tab=antispam');
        }

        if ((string) ($this->request()->get('tab')?->asString() ?: '') === 'design') {
            Redirect::to('/admin/themes#design');
        }

        $tab = SettingsTabs::normalize((string) ($this->request()->get('tab')?->asString() ?: ''));
        $values = Settings::withDefaults();
        $indexnowKeyUrl = '';
        if ($tab === 'seo') {
            $key = IndexNow::key();
            $values['seo.indexnow_key'] = $key;
            $indexnowKeyUrl = IndexNow::keyFileUrl($key);
        }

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
                    'value' => (string) Settings::get($field['key'], $field['default']),
                ];
            }
            $oauthProviders[] = [
                'id' => $provider->id(),
                'label' => $this->t($provider->label()),
                'callback' => OAuthService::redirectUri($provider->id()),
                'fields' => $fields,
            ];
        }

        return $this->adminRender('admin/settings/index', [
            'title' => $this->t('settings.title'),
            'active' => 'settings',
            'csrf' => Csrf::token(),
            'values' => $values,
            'indexnowKeyUrl' => $indexnowKeyUrl,
            'languages' => [
                'ru' => $this->t('nav.lang_ru'),
                'en' => $this->t('nav.lang_en'),
            ],
            'tab' => $tab,
            'tabLabel' => $this->t(SettingsTabs::labelKey($tab)),
            'settingsGroups' => $this->settingsGroups(),
            'hashIsSet' => (string) Settings::get('site.access_password_hash', '') !== '',
            'oauthProviders' => $oauthProviders,
            'reactionKinds' => Reaction::KINDS,
            'publishedPages' => LegalPages::publishedPages(),
            'privacyPage' => LegalPages::privacyPage(),
            'legalNeedsPolicy' => LegalPages::needsPolicy(),
            'analyticsNeedsPolicy' => LegalPages::analyticsNeedsPolicy(),
            'captchaNeedsPolicy' => LegalPages::captchaNeedsPolicy(),
            'authRoles' => [
                ['key' => 'admin', 'name' => $this->t('role.admin')],
                ['key' => 'moderator', 'name' => $this->t('role.moderator')],
                ['key' => 'user', 'name' => $this->t('role.user')],
            ],
        ]);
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

    /** Сохранить настройки выбранного раздела (POST). */
    /** Допустимый раздел настроек (для возврата на ту же вкладку). */
    private static function isTab(string $tab): bool
    {
        return SettingsTabs::has($tab);
    }

    public function saveSettings(): void
    {
        $requestedTab = trim((string) $this->request()->post('section')->asString());
        if ($requestedTab === 'captcha') {
            $requestedTab = 'antispam';
        }
        $initialBack = '/admin/settings' . (self::isTab($requestedTab) ? '?tab=' . $requestedTab : '');

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_expired'));
            Redirect::to($initialBack);
            return;
        }

        $result = (new SettingsService(
            new HlebRequestAdapter($this->request()),
            fn (string $key, array $params = []): string => $this->t($key, $params)
        ))->collect();

        $back = '/admin/settings' . (self::isTab((string) $result['section']) ? '?tab=' . $result['section'] : '');

        if ($result['status'] === 'error') {
            Session::setFlash('admin_error', (string) $result['error']);
            Redirect::to($back);
        }

        Settings::setMany($result['values']);

        // Счётчики аналитики меняют HTML и CSP — старые страницы не должны
        // отдаваться до истечения TTL.
        if (in_array($result['section'], ['analytics', 'access'], true)) {
            PageCache::flush();
        }

        Audit::log('settings.save', 'settings', null, ['section' => $result['section']]);
        $this->container->hooks()->doAction(Hooks::SETTINGS_SAVED, $result['values'], $result['section']);
        Session::setFlash('admin', $this->t('admin.settings_saved'));
        Redirect::to($back);
    }








    /** Действия SEO-вкладки: Яндекс Вебмастер и ручной пинг IndexNow. */
    public function indexingAction(): void
    {
        if (!$this->validCsrf('/admin/settings?tab=seo')) {
            return;
        }

        $action = trim((string) $this->request()->post('action')->asString());
        $ok = false;
        $message = $this->t('settings.indexing_unknown_action');

        switch ($action) {
            case 'webmaster_check':
                $result = YandexWebmaster::check();
                $ok = $result['ok'];
                $message = $ok
                    ? $this->t('settings.indexing_check_ok', [
                        'host' => $result['host_url'] !== '' ? $result['host_url'] : $result['host_id'],
                        'verified' => $result['verified'] ? $this->t('settings.indexing_verified') : $this->t('settings.indexing_not_verified'),
                    ])
                    : $this->t('settings.indexing_error', ['error' => $result['error']]);
                break;

            case 'webmaster_sitemap':
                $result = YandexWebmaster::submitSitemap();
                $ok = $result['ok'];
                $message = $ok
                    ? $this->t('settings.indexing_sitemap_ok', [
                        'url' => $result['sitemap_url'],
                        'note' => $result['already'] ? $this->t('settings.indexing_already') : '',
                    ])
                    : $this->t('settings.indexing_error', ['error' => $result['error']]);
                break;

            case 'webmaster_diagnostics':
                $result = YandexWebmaster::diagnostics();
                $ok = $result['ok'];
                if ($ok) {
                    $names = [];
                    foreach ($result['problems'] as $code => $problem) {
                        $state = is_array($problem) ? (string) ($problem['state'] ?? '') : '';
                        $names[] = (string) $code . ($state !== '' ? ' (' . $state . ')' : '');
                    }
                    $message = $names === []
                        ? $this->t('settings.indexing_no_problems')
                        : $this->t('settings.indexing_problems', ['list' => implode(', ', array_slice($names, 0, 20))]);
                } else {
                    $message = $this->t('settings.indexing_error', ['error' => $result['error']]);
                }
                break;

            case 'webmaster_recrawl':
                $url = trim((string) $this->request()->post('url')->value());
                if (preg_match('#^https?://#i', $url) !== 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
                    $message = $this->t('settings.indexing_bad_url');
                    break;
                }
                $result = YandexWebmaster::recrawl($url);
                $ok = $result['ok'];
                if ($ok) {
                    $message = $result['already']
                        ? $this->t('settings.indexing_recrawl_already')
                        : $this->t('settings.indexing_recrawl_ok', [
                            'task' => $result['task_id'],
                            'quota' => (string) $result['quota'],
                        ]);
                } else {
                    $message = $this->t('settings.indexing_error', ['error' => $result['error']]);
                }
                break;

            case 'indexnow_ping':
                $result = IndexNow::pingUrls([Url::absoluteFromApp('/')]);
                $ok = $result['ok'];
                $message = $ok
                    ? $this->t('settings.indexing_indexnow_ok', [
                        'status' => (string) $result['status'],
                        'sent' => (string) $result['sent'],
                    ])
                    : $this->t('settings.indexing_error', ['error' => $result['error']]);
                break;
        }

        Audit::log('settings.indexing', 'settings', null, ['action' => $action, 'ok' => $ok]);
        Session::setFlash($ok ? 'admin' : 'admin_error', $message);
        Redirect::to('/admin/settings?tab=seo');
    }

    /**
     * Проверка почты: отправить тестовое письмо на указанный адрес.
     */
    public function mailTest(): void
    {
        if (!$this->validCsrf('/admin/settings?tab=mail')) {
            return;
        }

        $to = trim((string) $this->request()->post('email')->asString());
        if ($to === '') {
            $to = \App\Models\Settings::value('mail.notify_email');
        }

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            Session::setFlash('admin_error', $this->t('admin.invalid_test_email'));
            Redirect::to('/admin/settings?tab=mail');
        }

        if (!\App\Services\Mail\Mailer::configured()) {
            Session::setFlash('admin_error', $this->t('admin.mail_not_configured'));
            Redirect::to('/admin/settings?tab=mail');
        }

        $ok = \App\Services\Mail\Mailer::send(
            $to,
            $this->t('admin.mail_test_subject'),
            $this->t('admin.mail_test_body', ['site' => htmlspecialchars((string) Settings::value('site.name'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')])
        );

        Session::setFlash(
            $ok ? 'admin' : 'admin_error',
            $ok ? $this->t('admin.mail_test_sent', ['email' => $to]) : $this->t('admin.mail_test_failed')
        );

        Redirect::to('/admin/settings?tab=mail');
    }
}
