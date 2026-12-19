<?php

declare(strict_types=1);

namespace App\Services\I18n;

/**
 * Язык интерфейса как объект с настройками из config/i18n.php.
 *
 * Код локали — канонический поддерживаемый (например, `ru` или `en`);
 * регион и язык выделяются из него при необходимости.
 */
final class Locale
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly string $code,
        private readonly array $config
    ) {
    }

    public function code(): string
    {
        return $this->code;
    }

    /** Языковая часть тега: en-US → en. */
    public function language(): string
    {
        $pos = strpos($this->code, '-');

        return $pos === false ? $this->code : substr($this->code, 0, $pos);
    }

    public function region(): ?string
    {
        $parts = explode('-', $this->code);

        return $parts[1] ?? null;
    }

    public function name(): string
    {
        return (string) ($this->config['name'] ?? $this->code);
    }

    /** Название языка на нём самом для переключателя. */
    public function nativeName(): string
    {
        return (string) ($this->config['native'] ?? $this->name());
    }

    /** Локаль для Intl/CLDR (например, ru_RU). */
    public function intl(): string
    {
        return (string) ($this->config['intl'] ?? $this->code);
    }

    /** Имя правил плюрализации (ru, en, ...). */
    public function pluralRule(): string
    {
        return (string) ($this->config['plural'] ?? $this->language());
    }

    /** Значение форматной настройки локали. */
    public function format(string $key, mixed $default = null): mixed
    {
        $formats = is_array($this->config['formats'] ?? null) ? $this->config['formats'] : [];

        return $formats[$key] ?? $default;
    }

    /**
     * Названия месяцев в родительном падеже (или обычные для en).
     *
     * @return list<string>
     */
    public function months(): array
    {
        $months = $this->config['months'] ?? [];

        return is_array($months) ? array_values(array_map('strval', $months)) : [];
    }

    /**
     * Названия месяцев в именительном падеже.
     *
     * @return list<string>
     */
    public function monthsNominative(): array
    {
        $months = $this->config['months_nominative'] ?? [];

        return is_array($months) ? array_values(array_map('strval', $months)) : [];
    }

    /** Символ валюты или её код, если символ не задан. */
    public function currencySymbol(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        $symbols = is_array($this->config['currency_symbols'] ?? null) ? $this->config['currency_symbols'] : [];

        $symbol = $symbols[$currency] ?? $currency;

        return is_string($symbol) && $symbol !== '' ? $symbol : $currency;
    }

    /**
     * Цепочка fallback для перевода отсутствующих ключей.
     *
     * Начинается с текущей локали и заканчивается языком по умолчанию.
     *
     * @return list<string>
     */
    public function fallbackChain(): array
    {
        $chain = [$this->code];

        foreach ((array) ($this->config['fallback'] ?? []) as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $canonical = Locales::canonical($candidate);
            if ($canonical !== null && !in_array($canonical, $chain, true)) {
                $chain[] = $canonical;
            }
        }

        $default = Locales::default();
        if (!in_array($default, $chain, true)) {
            $chain[] = $default;
        }

        return $chain;
    }
}
