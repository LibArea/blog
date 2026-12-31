<?php

declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Controllers\Concerns\Translates;
use App\Services\Auth\AuthService;
use App\Services\Cache\PageCache;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;

/**
 * Внешний вход: старт у провайдера и приём callback (Яндекс ID, VK ID, плагины).
 */
final class OAuthController extends Controller
{
    use Translates;

    public function start(string $provider): void
    {
        FrontSession::start();
        PageCache::disable();

        $auth = $this->container->auth();
        $userId = $auth->check() ? $auth->id() : null;

        $url = $this->container->oauthService()->startUrl($provider, $userId);
        if ($url === null) {
            $this->container->appSession()->setFlash($userId !== null ? 'account_error' : 'form', $this->t('oauth.error_disabled'));
            $this->container->appRedirect()->to($userId !== null ? route('account.index') : route('login'));

            return;
        }

        $this->container->appRedirect()->to($url);
    }

    public function callback(string $provider): void
    {
        FrontSession::start();
        PageCache::disable();

        $query = [];
        foreach (['code', 'state', 'device_id', 'error'] as $name) {
            $param = $this->request()->get($name);
            $value = $param !== null ? $param->value() : '';
            $query[$name] = is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
        }

        $result = $this->container->oauthService()->callback($provider, $query);

        if ($result['flash'] !== '' && $result['message'] !== '') {
            $this->container->appSession()->setFlash($result['flash'], $result['message']);
        }

        $this->container->appRedirect()->to($result['redirect']);
    }
}
