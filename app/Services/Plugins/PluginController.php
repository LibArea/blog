<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Services\Auth\AuthService;
use App\Services\I18n\TranslatorService;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use Hleb\Base\Controller;
use Hleb\Http403ForbiddenException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Базовый контроллер плагина: единые помощники для прав, CSRF, редиректов
 * и рендера шаблонов из namespace `@plugin-{slug}`.
 *
 * Плагин наследует этот класс вместо Hleb\Base\Controller и реализует
 * pluginSlug().
 */
abstract class PluginController extends Controller
{
    /** Slug плагина из манифеста (например, frontend-posts). */
    abstract protected function pluginSlug(): string;

    /**
     * Текущий авторизованный пользователь или null.
     *
     * @return array<string, mixed>|null
     */
    protected function currentUser(): ?array
    {
        return AuthService::current();
    }

    /** Есть ли у текущего пользователя право. */
    protected function can(string $capability): bool
    {
        return Gate::allowsCurrent($capability);
    }

    /** Требовать право или вернуть 403. */
    protected function requireCapability(string $capability): void
    {
        if (!$this->can($capability)) {
            throw new Http403ForbiddenException(TranslatorService::instance()->t('error.403.title'));
        }
    }

    /**
     * Требовать вход или вернуть 403.
     *
     * @return array<string, mixed>
     */
    protected function requireUser(): array
    {
        $user = $this->currentUser();
        if ($user === null) {
            throw new Http403ForbiddenException(TranslatorService::instance()->t('error.403.title'));
        }

        return $user;
    }

    /** Проверить CSRF из POST-поля. */
    protected function validCsrf(): bool
    {
        return Csrf::validate((string) $this->request()->post('csrf')->asString());
    }

    /**
     * Проверить CSRF или вернуть пользователя с сообщением во flash-памяти.
     *
     * Возвращает true, если проверка пройдена; при отказе делает редирект
     * и возвращает false — вызвавший метод должен сразу завершиться.
     */
    protected function validateCsrfOrRedirect(string $redirect, string $flashKey = 'admin_error', ?string $message = null): bool
    {
        if ($this->validCsrf()) {
            return true;
        }

        Session::setFlash($flashKey, $message ?? TranslatorService::instance()->t('error.session_short'));
        Redirect::to($redirect);

        return false;
    }

    /** Есть ли у текущего пользователя хотя бы одно из прав. */
    protected function canAny(string ...$capabilities): bool
    {
        foreach ($capabilities as $capability) {
            if ($this->can($capability)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Проверить вход и дополнительное условие доступа.
     *
     * Возвращает пользователя, если проверка пройдена, иначе — результат
     * $denied (обычно отрендеренную страницу-уведомление).
     *
     * @param callable(array<string, mixed>): bool $allow
     * @param callable(array<string, mixed>|null): string $denied
     * @return array<string, mixed>|string
     */
    protected function authorizeUser(callable $allow, callable $denied): array|string
    {
        $user = $this->currentUser();
        if ($user === null || !$allow($user)) {
            return $denied($user);
        }

        return $user;
    }

    /** Токен CSRF для форм плагина. */
    protected function csrfToken(): string
    {
        return Csrf::token();
    }

    /** Пришёл ли запрос через AJAX/fetch. */
    protected function isAjax(): bool
    {
        return $this->request()->isAjax();
    }

    /**
     * Отправить JSON-ответ.
     *
     * @param array<string, mixed> $payload
     */
    protected function json(array $payload, int $status = 200): string
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return '';
    }

    /** Числовой параметр маршрута (0, если отсутствует или не положительное число). */
    protected function routeParamInt(string $name): int
    {
        return $this->request()->param($name)->asPositiveInt();
    }

    /** Редирект на внутренний адрес. */
    protected function redirect(string $path): void
    {
        Redirect::to($path);
    }

    /** Записать сообщение во flash-память (например, перед редиректом). */
    protected function flash(string $key, string $message): void
    {
        Session::setFlash($key, $message);
    }

    /** Прочитать flash-сообщение как строку или null, если его нет. */
    protected function flashed(string $key): ?string
    {
        $value = Session::getFlash($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Перевести коды ошибок сервиса в сообщения по карте `key => текст`.
     *
     * @param array<int, mixed> $errors
     * @param array<string, mixed> $messages
     * @return list<string>
     */
    protected function errorMessages(array $errors, array $messages, string $fallbackKey = 'save_failed'): array
    {
        $fallback = (string) ($messages[$fallbackKey] ?? $fallbackKey);
        $result = [];

        foreach ($errors as $code) {
            $key = is_string($code) ? $code : $fallbackKey;
            $result[] = (string) ($messages[$key] ?? $fallback);
        }

        return $result;
    }

    /**
     * Подписи плагина из его языковых файлов.
     *
     * @param array<int, string> $keys
     * @return array<string, string>
     */
    protected function translateKeys(array $keys, string $prefix = ''): array
    {
        $translator = TranslatorService::instance();
        $base = 'plugin.' . $this->pluginSlug() . '.';
        $prefix = trim($prefix, '.');
        if ($prefix !== '') {
            $base .= $prefix . '.';
        }

        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $translator->t($base . $key);
        }

        return $result;
    }

    /** Настройки текущего плагина из манифеста. */
    protected function pluginSettings(): PluginSettings
    {
        return PluginSettings::for($this->pluginSlug());
    }

    /**
     * Отрисовать шаблон плагина из `templates/` (имя без .twig).
     *
     * @param array<string, mixed> $params
     */
    protected function renderPlugin(string $template, array $params = []): string
    {
        $name = '@plugin-' . $this->pluginSlug() . '/' . ltrim($template, '/');

        return $this->container->viewFinder()->render($name, $params);
    }
}
