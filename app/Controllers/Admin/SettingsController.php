<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Services\Hooks\Hooks;
use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Reaction;
use App\Models\Settings;
use App\Services\Admin\LegalPages;
use App\Services\Admin\SettingsService;
use App\Services\Admin\SettingsTabs;
use App\Services\Cache\PageCache;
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

        return $this->adminRender('admin/settings/index', [
            'title' => $this->t('settings.title'),
            'active' => 'settings',
            'csrf' => Csrf::token(),
            'values' => Settings::withDefaults(),
            'languages' => [
                'ru' => $this->t('nav.lang_ru'),
                'en' => $this->t('nav.lang_en'),
            ],
            'tab' => $tab,
            'tabLabel' => $this->t(SettingsTabs::labelKey($tab)),
            'settingsGroups' => $this->settingsGroups(),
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
            $this->request(),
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
        if ($result['section'] === 'analytics') {
            PageCache::flush();
        }

        Audit::log('settings.save', 'settings', null, ['section' => $result['section']]);
        $this->container->hooks()->doAction(Hooks::SETTINGS_SAVED, $result['values'], $result['section']);
        Session::setFlash('admin', $this->t('admin.settings_saved'));
        Redirect::to($back);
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
