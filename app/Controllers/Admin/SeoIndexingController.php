<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Http\Url;
use App\Services\Seo\IndexNow;
use App\Services\Seo\YandexWebmaster;
use App\Services\Security\Audit;
use Hleb\Base\Controller;

/**
 * Админка: SEO-действия — Яндекс Вебмастер и ручной пинг IndexNow.
 */
final class SeoIndexingController extends Controller
{
    use AdminHelpers;

    /** Действия SEO-вкладки: Яндекс Вебмастер и ручной пинг IndexNow. */
    public function indexingAction(): void
    {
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

        $this->container->auditService()->log('settings.indexing', 'settings', null, ['action' => $action, 'ok' => $ok]);
        $this->container->appSession()->setFlash($ok ? 'admin' : 'admin_error', $message);
        $this->container->appRedirect()->to(route('admin.settings.index') . '?tab=seo');
    }
}
