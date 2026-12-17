<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\Translates;
use App\Services\Access\SiteAccess;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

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
            Redirect::to('/');
        }

        return $this->container->viewFinder()->render('auth/access', [
            'hide_sidebar' => true,
            'title' => $this->t('access.title'),
            'seo' => [
                'title' => $this->t('access.title'),
                'robots' => 'noindex, nofollow',
            ],
            'csrf' => Csrf::token(),
            'error' => Session::getFlash('access_error'),
        ]);
    }

    public function submit(): void
    {
        FrontSession::start();

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('access_error', $this->t('error.session_expired'));
            Redirect::to('/access');
        }

        $throttleKey = 'site_access:' . Throttle::ip();
        if (!Throttle::attempt($throttleKey, 10, 600)) {
            Session::setFlash('access_error', $this->t('access.too_many'));
            Redirect::to('/access');
        }

        $password = (string) ($this->request()->post('password')->asString() ?? '');

        if (!SiteAccess::verifyPassword($password)) {
            Session::setFlash('access_error', $this->t('access.wrong'));
            Redirect::to('/access');
        }

        Throttle::clear($throttleKey);
        SiteAccess::unlock();
        Redirect::to('/');
    }
}
