<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Models\HlebRequestAdapter;
use App\Services\I18n\TranslatorService;
use Hleb\Base\Controller;
use Hleb\Http403ForbiddenException;

/**
 * Базовый контроллер плагина: тонкая обёртка над Hleb-контроллером.
 *
 * Вся логика помощников (права, CSRF, flash-сообщения, редиректы, переводы,
 * настройки плагина) вынесена в App\Services\Plugins\PluginHost. Здесь остаются
 * только Hleb-контроллер (запрос и контейнер) и штатная 403-ошибка фреймворка.
 * Плагин наследует этот класс вместо Hleb\Base\Controller и реализует pluginSlug().
 */
abstract class PluginController extends Controller
{
    private ?PluginHost $pluginHost = null;

    /** Slug плагина из манифеста (например, frontend-posts). */
    abstract protected function pluginSlug(): string;

    private function host(): PluginHost
    {
        return $this->pluginHost ??= new PluginHost(
            $this->pluginSlug(),
            new HlebRequestAdapter($this->request()),
            $this->container->appSession(),
            $this->container->appRedirect(),
            $this->container->gate(),
            $this->container->plugins(),
            $this->container->typedSettings(),
        );
    }

    /**
     * Текущий авторизованный пользователь или null.
     *
     * @return array<string, mixed>|null
     */
    protected function currentUser(): ?array
    {
        return $this->host()->currentUser();
    }

    /** Есть ли у текущего пользователя право. */
    protected function can(string $capability): bool
    {
        return $this->host()->can($capability);
    }

    /** Требовать право или вернуть 403. */
    protected function requireCapability(string $capability): void
    {
        if (!$this->host()->can($capability)) {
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
        $user = $this->host()->currentUser();
        if ($user === null) {
            throw new Http403ForbiddenException(TranslatorService::instance()->t('error.403.title'));
        }

        return $user;
    }

    /** Проверить CSRF из POST-поля. */
    protected function validCsrf(): bool
    {
        return $this->host()->validCsrf();
    }

    /**
     * Проверить CSRF или вернуть пользователя с сообщением во flash-памяти.
     *
     * Возвращает true, если проверка пройдена; при отказе делает редирект
     * и возвращает false — вызвавший метод должен сразу завершиться.
     */
    protected function validateCsrfOrRedirect(string $redirect, string $flashKey = 'admin_error', ?string $message = null): bool
    {
        return $this->host()->validateCsrfOrRedirect($redirect, $flashKey, $message);
    }

    /** Есть ли у текущего пользователя хотя бы одно из прав. */
    protected function canAny(string ...$capabilities): bool
    {
        return $this->host()->canAny(...$capabilities);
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
        return $this->host()->authorizeUser($allow, $denied);
    }

    /** Токен CSRF для форм плагина. */
    protected function csrfToken(): string
    {
        return $this->host()->csrfToken();
    }

    /** Пришёл ли запрос через AJAX/fetch. */
    protected function isAjax(): bool
    {
        return $this->host()->isAjax();
    }

    /**
     * Отправить JSON-ответ.
     *
     * @param array<string, mixed> $payload
     */
    protected function json(array $payload, int $status = 200): string
    {
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');
        if ($status !== 200) {
            $this->response()->setStatus($status);
        }

        return $this->host()->json($payload);
    }

    /** Числовой параметр маршрута (0, если отсутствует или не положительное число). */
    protected function routeParamInt(string $name): int
    {
        return $this->host()->routeParamInt($name);
    }

    /** Редирект на внутренний адрес. */
    protected function redirect(string $path): void
    {
        $this->host()->redirect($path);
    }

    /** Записать сообщение во flash-память (например, перед редиректом). */
    protected function flash(string $key, string $message): void
    {
        $this->host()->flash($key, $message);
    }

    /** Прочитать flash-сообщение как строку или null, если его нет. */
    protected function flashed(string $key): ?string
    {
        return $this->host()->flashed($key);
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
        return $this->host()->errorMessages($errors, $messages, $fallbackKey);
    }

    /**
     * Подписи плагина из его языковых файлов.
     *
     * @param array<int, string> $keys
     * @return array<string, string>
     */
    protected function translateKeys(array $keys, string $prefix = ''): array
    {
        return $this->host()->translateKeys($keys, $prefix);
    }

    /** Настройки текущего плагина из манифеста. */
    protected function pluginSettings(): PluginSettings
    {
        return $this->host()->pluginSettings();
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
