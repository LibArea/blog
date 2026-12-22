<?php

declare(strict_types=1);

namespace App\Services\Seo;

/**
 * Проверка орфографии через API Яндекс.Спеллера.
 */
final class YandexSpeller
{
    public const ENDPOINT = 'https://speller.yandex.net/services/spellservice.json/checkText';

    private const TIMEOUT = 8;

    private const MAX_TEXT = 100000;

    /**
     * @return array{ok:bool,error:string,errors:list<array{word:string,suggestions:list<string>,code:int,pos:int,len:int}>}
     */
    public static function check(string $text): array
    {
        $text = self::plainText($text);
        if ($text === '') {
            return ['ok' => true, 'error' => '', 'errors' => []];
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            $text = mb_substr($text, 0, self::MAX_TEXT);
        }

        $response = self::post([
            'text' => $text,
            'lang' => 'ru,en',
            'options' => 0,
            'format' => 'plain',
        ]);

        if ($response['error'] !== '') {
            return ['ok' => false, 'error' => $response['error'], 'errors' => []];
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'Спеллер вернул некорректный ответ.', 'errors' => []];
        }

        $errors = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $suggestions = [];
            foreach ((array) ($item['s'] ?? []) as $suggestion) {
                if (is_scalar($suggestion) && (string) $suggestion !== '') {
                    $suggestions[] = (string) $suggestion;
                }
            }
            $errors[] = [
                'word' => (string) ($item['word'] ?? ''),
                'suggestions' => $suggestions,
                'code' => (int) ($item['code'] ?? 0),
                'pos' => (int) ($item['pos'] ?? 0),
                'len' => (int) ($item['len'] ?? 0),
            ];
        }

        return ['ok' => true, 'error' => '', 'errors' => $errors];
    }

    /**
     * Текст без HTML-разметки редактора и раскодированных сущностей.
     *
     * EditorJS хранит в блоках готовый HTML (жирный, ссылки, сущности);
     * спеллер не должен принимать теги за слова.
     */
    public static function plainText(string $text): string
    {
        $plain = strip_tags($text);
        $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = strip_tags($plain);
        $plain = preg_replace('/[\s\x{00A0}]+/u', ' ', $plain) ?? $plain;

        return trim($plain);
    }

    /**
     * @param array<string, scalar> $data
     * @return array{body:string,error:string}
     */
    private static function post(array $data): array
    {
        $body = http_build_query($data);

        if (function_exists('curl_init')) {
            $ch = curl_init(self::ENDPOINT);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded; charset=utf-8'],
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            ]);
            $result = curl_exec($ch);
            $error = $result === false ? (string) curl_error($ch) : '';
            curl_close($ch);

            return ['body' => $result === false ? '' : (string) $result, 'error' => $error];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded; charset=utf-8\r\n",
                'content' => $body,
                'timeout' => self::TIMEOUT,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents(self::ENDPOINT, false, $context);

        return [
            'body' => is_string($result) ? $result : '',
            'error' => $result === false ? 'Сервис проверки орфографии недоступен.' : '',
        ];
    }
}
