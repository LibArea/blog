<?php

declare(strict_types=1);

namespace App\Services\OAuth;

/**
 * Провайдер внешнего входа (Яндекс ID, VK ID, провайдер плагина).
 *
 * Ядро ведёт state/PKCE, хранит привязки и сессию, а провайдер только собирает
 * адрес авторизации, обменивает код на пользователя и описывает свои поля
 * настроек для вкладки «Вход через ID».
 */
interface OAuthProvider
{
    /** Машинный идентификатор: латиница, цифры, дефис, подчёркивание, до 32 символов. */
    public function id(): string;

    /** Ключ перевода с названием провайдера. */
    public function label(): string;

    /**
     * Поля настроек провайдера для админки.
     *
     * Ключ массива — имя поля в форме (`oauth[<id>][<name>]`), `key` — ключ
     * в таблице `settings`. Тип `bool` сохраняется как '1'/'0', остальные —
     * строка до 255 символов.
     *
     * @return array<string, array{
     *     key: string, type: string, label: string, help: string,
     *     placeholder: string, default: string
     * }>
     */
    public function settings(): array;

    /** Включён ли провайдер и заполнены ли обязательные настройки. */
    public function isEnabled(): bool;

    /** Адрес страницы авторизации провайдера. */
    public function authorizationUrl(string $state, string $redirectUri, string $codeVerifier): string;

    /**
     * Обменять код на данные пользователя.
     *
     * @param array<string, string> $params дополнительные параметры callback (например, device_id VK ID)
     * @return array{id: string, email: ?string, name: ?string, email_verified: bool}|null
     */
    public function fetchUser(string $code, string $redirectUri, string $codeVerifier, array $params = []): ?array;
}
