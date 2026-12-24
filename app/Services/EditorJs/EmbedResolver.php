<?php

declare(strict_types=1);

namespace App\Services\EditorJs;

use App\Bootstrap\BaseContainer;
use App\Services\Hooks\Hooks;
use App\Services\Hooks\HookManager;

/**
 * Правила встройки внешнего контента (config/embeds.php).
 *
 * В блоке «embed» хранится только ссылка автора. Провайдер и адрес iframe
 * вычисляются при рендере по актуальным правилам: если сервис сменил формат
 * ссылок, достаточно поправить config/embeds.php, и старые записи заработают.
 */
final class EmbedResolver
{
    /** @var array<string, array{title:string,hosts:list<string>,patterns:list<string>,iframe:string,ratio:string,allow:string}>|null */
    private ?array $rules = null;

    public function __construct(private readonly ?HookManager $hooks = null)
    {
    }

    /**
     * @return array<string, array{title:string,hosts:list<string>,patterns:list<string>,iframe:string,ratio:string,allow:string}>
     */
    public function rules(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        $file = dirname(__DIR__, 3) . '/config/embeds.php';
        $raw = is_file($file) ? require $file : [];
        if (!is_array($raw)) {
            $raw = [];
        }

        $hooks = $this->hooks();
        if ($hooks !== null) {
            $raw = $hooks->applyFilters(Hooks::FILTER_EMBED_RULES, $raw);
            if (!is_array($raw)) {
                $raw = [];
            }
        }

        $rules = [];
        foreach ($raw as $provider => $rule) {
            if (!is_string($provider) || preg_match('/^[a-z0-9_-]{1,32}$/i', $provider) !== 1 || !is_array($rule)) {
                continue;
            }

            $title = trim((string) (is_scalar($rule['title'] ?? null) ? $rule['title'] : ''));
            $iframe = trim((string) (is_scalar($rule['iframe'] ?? null) ? $rule['iframe'] : ''));
            if ($iframe === '' || preg_match('#^https://#i', $iframe) !== 1) {
                continue;
            }

            $hosts = [];
            foreach ((array) ($rule['hosts'] ?? []) as $host) {
                if (is_string($host)) {
                    $host = rtrim(trim($host), '/');
                    if (preg_match('#^https://[a-z0-9.-]+(:[0-9]+)?$#i', $host) === 1) {
                        $hosts[] = strtolower($host);
                    }
                }
            }
            if ($hosts === []) {
                $parts = parse_url($iframe);
                if (is_array($parts) && is_string($parts['host'] ?? null)) {
                    $hosts[] = 'https://' . strtolower($parts['host']);
                }
            }
            if ($hosts === []) {
                continue;
            }

            $patterns = [];
            foreach ((array) ($rule['patterns'] ?? []) as $pattern) {
                if (is_string($pattern) && $pattern !== '' && @preg_match($pattern, '') !== false) {
                    $patterns[] = $pattern;
                }
            }
            if ($patterns === []) {
                continue;
            }

            $ratio = trim((string) (is_scalar($rule['ratio'] ?? null) ? $rule['ratio'] : ''));
            $ratio = preg_replace('/[^a-z0-9_-]/i', '', $ratio) ?? '';
            if ($ratio === '') {
                $ratio = '16x9';
            }

            $allow = trim((string) (is_scalar($rule['allow'] ?? null) ? $rule['allow'] : ''));

            $rules[$provider] = [
                'title' => $title !== '' ? $title : $provider,
                'hosts' => array_values(array_unique($hosts)),
                'patterns' => $patterns,
                'iframe' => $iframe,
                'ratio' => $ratio,
                'allow' => $allow,
            ];
        }

        return $this->rules = $rules;
    }

    /**
     * @return array{provider:string,title:string,src:string,ratio:string,allow:string}|null
     */
    public function resolve(string $input): ?array
    {
        $url = TextSanitizer::url(trim($input));
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }

        foreach ($this->rules() as $provider => $rule) {
            foreach ($rule['patterns'] as $pattern) {
                if (@preg_match($pattern, $url, $match) !== 1) {
                    continue;
                }

                $src = $this->buildSrc($rule['iframe'], $match, $rule['hosts']);
                if ($src === null) {
                    continue;
                }

                return [
                    'provider' => $provider,
                    'title' => $rule['title'],
                    'src' => $src,
                    'ratio' => $rule['ratio'],
                    'allow' => $rule['allow'],
                ];
            }
        }

        return null;
    }

    /** @return list<string> Источники frame-src для Content-Security-Policy. */
    public function cspHosts(): array
    {
        $out = [];
        $seen = [];
        foreach ($this->rules() as $rule) {
            foreach ($rule['hosts'] as $host) {
                if (!isset($seen[$host])) {
                    $seen[$host] = true;
                    $out[] = $host;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<int|string, mixed> $match
     * @param list<string> $hosts
     */
    private function buildSrc(string $template, array $match, array $hosts): ?string
    {
        $failed = false;
        $src = preg_replace_callback(
            '/\{([a-z_][a-z0-9_]*)\}/i',
            static function (array $m) use ($match, &$failed): string {
                $value = $match[$m[1]] ?? null;
                if (!is_string($value) || $value === '') {
                    $failed = true;

                    return '';
                }

                return rawurlencode($value);
            },
            $template
        );

        if ($failed || !is_string($src) || preg_match('/[{}]/', $src) === 1) {
            return null;
        }

        $parts = parse_url($src);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || !is_string($parts['host'] ?? null)) {
            return null;
        }

        $host = strtolower($parts['host']);
        foreach ($hosts as $allowed) {
            $allowedHost = parse_url($allowed, PHP_URL_HOST);
            if (is_string($allowedHost) && strtolower($allowedHost) === $host) {
                return $src;
            }
        }

        return null;
    }

    private function hooks(): ?HookManager
    {
        if ($this->hooks !== null) {
            return $this->hooks;
        }

        try {
            return BaseContainer::instance()->hooks();
        } catch (\Throwable) {
            return null;
        }
    }
}
