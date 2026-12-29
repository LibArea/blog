<?php

declare(strict_types=1);

namespace Plugins\Newsletter;

use App\Services\I18n\TranslatorService;
use App\Services\Plugins\PluginController;

/**
 * Админка рассылки: выпуски, ручной запуск отправки, подписчики.
 *
 * Доступ закрыт AdminMiddleware (маршруты в routes-admin.php) и правом
 * plugin.manage в меню.
 */
final class AdminController extends PluginController
{
    private const FLASH_OK = 'newsletter_admin_ok';
    private const FLASH_ERR = 'newsletter_admin_err';

    protected function pluginSlug(): string
    {
        return 'newsletter';
    }

    /** GET /plugin/newsletter — список выпусков и форма создания. */
    public function index(): string
    {
        $service = new NewsletterService();

        return $this->renderPlugin('admin/index', [
            'title' => $this->t('admin_title'),
            'stats' => $service->stats(),
            'campaigns' => $service->campaigns(100),
            'posts' => $service->publishablePosts(100),
            'flash_ok' => $this->flashed(self::FLASH_OK),
            'flash_err' => $this->flashed(self::FLASH_ERR),
        ]);
    }

    /** POST /plugin/newsletter/campaigns — создать черновик выпуска из записи. */
    public function create(): string
    {
        $postId = $this->request()->post('entry_id')->asPositiveInt();
        $userId = (int) ($this->currentUser()['id'] ?? 0);

        $result = (new NewsletterService())->createCampaign($postId, $userId);
        if (!$result['ok']) {
            $this->flash(self::FLASH_ERR, $this->t('admin_error_' . $this->errorKey((string) ($result['error'] ?? ''))));
        } else {
            $this->flash(self::FLASH_OK, $this->t('admin_flash_created'));
        }

        $this->redirect($this->adminUrl());

        return '';
    }

    /** POST /plugin/newsletter/campaigns/{id}/send — поставить выпуск в очередь. */
    public function send(): string
    {
        $id = $this->routeParamInt('id');
        $result = (new NewsletterService())->startCampaign($id);
        if (!$result['ok']) {
            $this->flash(self::FLASH_ERR, $this->t('admin_error_' . $this->errorKey((string) ($result['error'] ?? ''))));
        } else {
            $this->flash(self::FLASH_OK, $this->t('admin_flash_queued', ['total' => $result['total']]));
        }

        $this->redirect($this->adminUrl());

        return '';
    }

    /** POST /plugin/newsletter/campaigns/{id}/test — тестовое письмо себе. */
    public function test(): string
    {
        $id = $this->routeParamInt('id');
        $campaign = $id > 0 ? (new NewsletterService())->campaign($id) : null;
        $user = $this->currentUser();
        $email = trim((string) ($user['email'] ?? ''));

        if ($campaign === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->flash(self::FLASH_ERR, $this->t('admin_error_generic'));
        } elseif ((new NewsletterMailer())->sendTest($campaign, $email)) {
            $this->flash(self::FLASH_OK, $this->t('admin_flash_test', ['email' => $email]));
        } else {
            $this->flash(self::FLASH_ERR, $this->t('admin_flash_test_failed'));
        }

        $this->redirect($this->adminUrl());

        return '';
    }

    /** POST /plugin/newsletter/campaigns/{id}/cancel — отменить выпуск. */
    public function cancel(): string
    {
        $id = $this->routeParamInt('id');
        (new NewsletterService())->cancelCampaign($id);
        $this->flash(self::FLASH_OK, $this->t('admin_flash_cancelled'));
        $this->redirect($this->adminUrl());

        return '';
    }

    /** GET /plugin/newsletter/subscribers — список подписчиков. */
    public function subscribers(): string
    {
        $service = new NewsletterService();

        return $this->renderPlugin('admin/subscribers', [
            'title' => $this->t('admin_subscribers_title'),
            'stats' => $service->stats(),
            'subscribers' => $service->subscribers(500),
            'flash_ok' => $this->flashed(self::FLASH_OK),
            'flash_err' => $this->flashed(self::FLASH_ERR),
        ]);
    }

    /** POST /plugin/newsletter/subscribers/{id}/delete — удалить подписчика. */
    public function deleteSubscriber(): string
    {
        $id = $this->routeParamInt('id');
        if ($id > 0) {
            (new NewsletterService())->deleteSubscriber($id);
            $this->flash(self::FLASH_OK, $this->t('admin_flash_deleted'));
        }

        $this->redirect($this->adminUrl() . '/subscribers');

        return '';
    }

    private function adminUrl(): string
    {
        return route('plugin.newsletter.admin');
    }

    /** Код ошибки сервиса → суффикс языкового ключа admin_error_*. */
    private function errorKey(string $error): string
    {
        return match ($error) {
            'post', 'exists', 'state', 'no_subscribers', 'not_found' => $error,
            default => 'generic',
        };
    }

    /** @param array<string, scalar> $params */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->pluginText($this->pluginSlug(), $key, $params);
    }
}
