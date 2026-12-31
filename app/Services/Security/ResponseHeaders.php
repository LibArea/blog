<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Bootstrap\Env;
use App\Repositories\SettingsLocator;
use App\Services\Access\SiteAccess;
use App\Services\Analytics\Analytics;
use App\Services\EditorJs\EmbedResolver;
use App\Services\Payments\PaymentGateways;

/**
 * Глобальная политика безопасности HTTP-заголовков.
 *
 * Вынесена из ControllerEvent: применяется к ответу каждого HTML-контроллера
 * и к страницам из кэша. Заголовки ставятся напрямую через header(), потому что
 * отдача из кэша завершает запрос через exit и отложенные заголовки не доходят.
 *   - X-Frame-Options: DENY            — запрет встраивания во фреймы (clickjacking)
 *   - X-Content-Type-Options: nosniff   — запрет переопределения MIME-типа
 *   - Referrer-Policy: strict-origin-when-cross-origin
 *   - Permissions-Policy: ограничение чувствительных возможностей браузера
 *   - Content-Security-Policy: CSP
 *   - HSTS (только по HTTPS)
 */
final class ResponseHeaders
{
    public static function apply(): void
    {
        $secure = SessionPolicy::isSecureRequest($_SERVER);

        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        $debugOn = Env::debug();

        $cspScript = [];
        $cspFrame = [];
        $cspConnect = [];
        $cspForm = [];

        // Домены капчи разрешаем, только если она настроена и включена.
        try {
            $captcha = \App\Bootstrap\ContainerFactory::getSingleton(Captcha::class);
            if ($captcha instanceof Captcha) {
                $captchaSources = $captcha->cspSources();
                if ($captchaSources !== []) {
                    $cspScript = array_merge($cspScript, $captchaSources['script']);
                    $cspFrame = array_merge($cspFrame, $captchaSources['frame']);
                    $cspConnect = array_merge($cspConnect, $captchaSources['connect']);
                }
            }
        } catch (\Throwable) {
            // Настройки недоступны — оставляем строгий CSP.
        }

        // Счётчики аналитики добавляют свои домены только когда включены.
        try {
            $analytics = \App\Bootstrap\ContainerFactory::getSingleton(Analytics::class);
            if ($analytics instanceof Analytics) {
                $analyticsSources = $analytics->cspSources();
                $cspScript = array_merge($cspScript, $analyticsSources['script']);
                $cspConnect = array_merge($cspConnect, $analyticsSources['connect']);
            }
        } catch (\Throwable) {
            // Без аналитики CSP остаётся строгим.
        }

        // Блок «Встройка»: домены iframe-провайдеров из config/embeds.php.
        try {
            $cspFrame = array_merge($cspFrame, (new EmbedResolver())->cspHosts());
        } catch (\Throwable) {
            // Правила недоступны — оставляем строгий CSP.
        }

        // Платёжные шлюзы: Chrome проверяет form-action и на редиректе после POST.
        try {
            $cspForm = PaymentGateways::formActionOrigins();
        } catch (\Throwable) {
            // Шлюзы недоступны — оставляем form-action только для своего домена.
        }

        // Заголовки ставим напрямую через header(): для страниц из кэша serveCached()
        // завершает запрос через exit, и отложенные заголовки Response до клиента
        // не доходят — CSP оставался бы статическим из public/index.php, без доменов капчи.
        // Сама политика — в едином App\Services\Security\Csp.
        header('Content-Security-Policy: ' . Csp::policy($debugOn, $cspScript, $cspFrame, $cspConnect, $cspForm));

        if ($secure) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }

        // Демо-стенд не должен попадать в поиск.
        try {
            if (SettingsLocator::get()->flag('service.demo')) {
                header('X-Robots-Tag: noindex, nofollow');
            }
        } catch (\Throwable) {
            // Настройки недоступны — заголовок просто не ставим.
        }

        // Запрет индексации: явный флаг site.noindex или любой закрытый режим.
        try {
            $siteAccess = \App\Bootstrap\ContainerFactory::getSingleton(SiteAccess::class);
            if ($siteAccess instanceof SiteAccess && $siteAccess->noindex()) {
                header('X-Robots-Tag: noindex, nofollow');
            }
        } catch (\Throwable) {
            // Настройки недоступны — заголовок просто не ставим.
        }
    }
}
