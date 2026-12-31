<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Contracts\Redirect;
use App\Contracts\Request;
use App\Contracts\Session;
use App\Services\Auth\AuthService;
use App\Services\I18n\TranslatorService;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Settings\TypedSettings;

/**
 * Помощники контроллеров плагинов без привязки к Hleb.
 *
 * Права, CSRF, flash-сообщения, редиректы и переводы: вся логика здесь,
 * а PluginController — тонкая обёртка-наследник Hleb-контроллера, которая
 * делегирует сюда. Редирект и сессия идут через контракты контейнера.
 */
final class PluginHost
{
    public function __construct(
        private readonly string $slug,
        private readonly Request $request,
        private readonly Session $session,
        private readonly Redirect $redirect,
        private readonly Gate $gate,
        private readonly PluginManager $plugins,
        private readonly TypedSettings $settings,
    ) {
    }

    /** Slug плагина из манифеста. */
    public function slug(): string
    {
        return $this->slug;
    }

    /**
     * Текущий авторизованный пользователь или null.
     *
     * @return array<string, mixed>|null
     */
    public function currentUser(): ?array
    {
        return AuthService::current();
    }

    /** Есть ли у текущего пользователя право. */
    public function can(string $capability): bool
    {
        return $this->gate->allowsCurrent($capability);
    }

    /** Есть ли у текущего пользователя хотя бы одно из прав. */
    public function canAny(string ...$capabilities): bool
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
    public function authorizeUser(callable $allow, callable $denied): array|string
    {
        $user = $this->currentUser();
        if ($user === null || !$allow($user)) {
            return $denied($user);
        }

        return $user;
    }

    /** Проверить CSRF из POST-поля. */
    public function validCsrf(): bool
    {
        return Csrf::validate((string) $this->request->post('csrf')->asString());
    }

    /**
     * Проверить CSRF или вернуть пользователя с сообщением во flash-памяти.
     *
     * Возвращает true, если проверка пройдена; при отказе делает редирект
     * и возвращает false — вызвавший метод должен сразу завершиться.
     */
    public function validateCsrfOrRedirect(string $redirect, string $flashKey = 'admin_error', ?string $message = null): bool
    {
        if ($this->validCsrf()) {
            return true;
        }

        $this->session->setFlash($flashKey, $message ?? TranslatorService::instance()->t('error.session_short'));
        $this->redirect->to($redirect);

        return false;
    }

    /** Токен CSRF для форм плагина. */
    public function csrfToken(): string
    {
        return Csrf::token();
    }

    /** Пришёл ли запрос через AJAX/fetch. */
    public function isAjax(): bool
    {
        return $this->request->isAjax();
    }

    /**
     * Сериализовать JSON-ответ.
     *
     * Тело возвращается строкой, а не печатается через echo: иначе ответ
     * уходит до того, как фреймворк выставит заголовки, и после контроллера
     * `ResponseHeaders::apply()` получает «headers already sent».
     *
     * @param array<string, mixed> $payload
     */
    public function json(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Числовой параметр маршрута (0, если отсутствует или не положительное число). */
    public function routeParamInt(string $name): int
    {
        return $this->request->param($name)->asPositiveInt();
    }

    /** Редирект на внутренний адрес. */
    public function redirect(string $path): void
    {
        $this->redirect->to($path);
    }

    /** Записать сообщение во flash-память (например, перед редиректом). */
    public function flash(string $key, string $message): void
    {
        $this->session->setFlash($key, $message);
    }

    /** Прочитать flash-сообщение как строку или null, если его нет. */
    public function flashed(string $key): ?string
    {
        $value = $this->session->getFlash($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Перевести коды ошибок сервиса в сообщения по карте `key => текст`.
     *
     * @param array<int, mixed> $errors
     * @param array<string, mixed> $messages
     * @return list<string>
     */
    public function errorMessages(array $errors, array $messages, string $fallbackKey = 'save_failed'): array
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
    public function translateKeys(array $keys, string $prefix = ''): array
    {
        $translator = TranslatorService::instance();
        $base = 'plugin.' . $this->slug . '.';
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
    public function pluginSettings(): PluginSettings
    {
        $manifest = $this->plugins->manifest($this->slug);

        return new PluginSettings(
            $this->slug,
            (array) ($manifest['settings']['fields'] ?? []),
            $this->settings,
        );
    }
}
