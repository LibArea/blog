<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Провайдер счётчика аналитики: Метрика, GA4, Matomo и т. п.
 *
 * Провайдер не печатает HTML и не выполняет JS. Он описывает, как проверить
 * идентификатор, какой внешний скрипт загрузить и какие домены разрешить в CSP.
 * Инициализацию выполняет общий `assets/js/analytics.js`.
 */
interface AnalyticsProvider
{
    public function id(): string;

    /** Ключ перевода с названием провайдера. */
    public function label(): string;

    /** Ключ перевода с подписью поля идентификатора. */
    public function counterLabel(): string;

    /** Плейсхолдер поля идентификатора. */
    public function placeholder(): string;

    /** Настройка, в которой хранится идентификатор. */
    public function settingKey(): string;

    public function isValid(string $counterId): bool;

    /** Внешний скрипт провайдера или null, если он не нужен. */
    public function scriptUrl(string $counterId): ?string;

    /**
     * Домены для CSP.
     *
     * @return array{script: array<int, string>, connect: array<int, string>}
     */
    public function hosts(): array;
}
