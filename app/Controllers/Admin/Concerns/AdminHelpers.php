<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Concerns;

use App\Services\I18n\TranslatorService;
use App\Services\Security\Csrf;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Общие помощники контроллеров админки: перевод, CSRF, JSON, рендер.
 */
trait AdminHelpers
{
    /**
     * Перевод строки интерфейса.
     *
     * @param array<string, string|int|float> $params
     */
    protected function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }


    /** Проверка CSRF для POST-действий админки: при провале — флеш и редирект. */
    protected function validCsrf(string $back): bool
    {
        if (Csrf::validate($this->request()->post('csrf')->asString())) {
            return true;
        }

        Session::setFlash('admin_error', $this->t('error.session_short'));
        Redirect::to($back);

        return false;
    }


    /**
     * JSON-ответ.
     *
     * @param array<string, mixed> $data
     */
    protected function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"success":0}';
    }


    /**
     * Рендер внутри layout админки с проверкой прав администратора.
     *
     * @param array<string, mixed> $params
     */
    protected function adminRender(string $template, array $params = []): string
    {
        return $this->container->viewFinder()->render($template, $params);
    }

}
