<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\Translates;
use App\Services\Access\SiteAccess;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;

/**
 * Страница входа по общему паролю для закрытого сайта (режим password).
 */
final class AccessController extends Controller
{
    use Translates;

    public function form(): string
    {
        FrontSession::start();

        if (SiteAccess::mode() !== SiteAccess::MODE_PASSWORD || SiteAccess::unlocked()) {
            $this->container->appRedirect()->to(content_route('homepage'));
        }

        return $this->container->viewFinder()->render('auth/access', [
            'hide_sidebar' => true,
            'title' => $this->t('access.title'),
            'seo' => [
                'title' => $this->t('access.title'),
                'robots' => 'noindex, nofollow',
            ],
            'csrf' => Csrf::token(),
            'error' => $this->container->appSession()->getFlash('access_error'),
        ]);
    }

    public function submit(): void
    {
        FrontSession::start();


        $throttleKey = 'site_access:' . Throttle::ip();
        if (!Throttle::attempt($throttleKey, 10, 600)) {
            $this->container->appSession()->setFlash('access_error', $this->t('access.too_many'));
            $this->container->appRedirect()->to(route('site.access'));
        }

        $password = (string) ($this->request()->post('password')->asString() ?? '');

        if (!SiteAccess::verifyPassword($password)) {
            $this->container->appSession()->setFlash('access_error', $this->t('access.wrong'));
            $this->container->appRedirect()->to(route('site.access'));
        }

        Throttle::clear($throttleKey);
        SiteAccess::unlock();
        $this->container->appRedirect()->to(content_route('homepage'));
    }
}
