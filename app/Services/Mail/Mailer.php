<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Services\Http\Url;

/**
 * Отправка писем: SMTP, встроенная mail() или запись в лог (для отладки).
 *
 * Настройки: mail.transport (smtp|mail|log), mail.host, mail.port, mail.secure (tls|ssl|none),
 * mail.user, mail.pass, mail.from, mail.from_name.
 */
final class Mailer
{
    private const TIMEOUT = 10;

    /** Настроена ли отправка настолько, чтобы пробовать. */
    public static function configured(): bool
    {
        return match (\App\Repositories\SettingsLocator::get()->value('mail.transport')) {
            'smtp' => \App\Repositories\SettingsLocator::get()->value('mail.host') !== '' && \App\Repositories\SettingsLocator::get()->value('mail.from') !== '',
            'mail' => \App\Repositories\SettingsLocator::get()->value('mail.from') !== '',
            'log' => true,
            default => false,
        };
    }

    public static function fromAddress(): string
    {
        $from = \App\Repositories\SettingsLocator::get()->value('mail.from');

        return $from !== '' ? $from : 'no-reply@' . (Url::appHost() ?: 'localhost');
    }

    /**
     * Отправить письмо. Возвращает false при ошибке транспорта.
     *
     * @param list<string> $headers дополнительные заголовки вида «Name: value»
     *                             из белого списка (рассылки: List-Unsubscribe и т.п.).
     */
    public static function send(string $to, string $subject, string $html, array $headers = []): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $extra = self::filterHeaders($headers);

        return match (\App\Repositories\SettingsLocator::get()->value('mail.transport')) {
            'smtp' => self::sendSmtp($to, $subject, $html, $extra),
            'mail' => self::sendNative($to, $subject, $html, $extra),
            'log' => self::writeLog($to, $subject, $html, $extra),
            default => false,
        };
    }

    /**
     * Только безопасные заголовки рассылки: без переводов строк и чужих полей.
     *
     * @param array<int, mixed> $headers
     * @return list<string>
     */
    private static function filterHeaders(array $headers): array
    {
        $allowed = ['list-unsubscribe', 'list-unsubscribe-post', 'precedence', 'auto-submitted', 'reply-to'];
        $out = [];

        foreach ($headers as $header) {
            if (!is_string($header)) {
                continue;
            }

            $header = trim(str_replace(["\r", "\n"], '', $header));
            $pos = strpos($header, ':');
            if ($pos === false || $pos === 0) {
                continue;
            }

            if (!in_array(strtolower(trim(substr($header, 0, $pos))), $allowed, true)) {
                continue;
            }

            $out[] = $header;
        }

        return $out;
    }

    /**
     * Записать письмо в storage/logs/mail.log — режим разработки.
     *
     * @param list<string> $extraHeaders
     */
    private static function writeLog(string $to, string $subject, string $html, array $extraHeaders = []): bool
    {
        $dir = dirname(__DIR__, 3) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $plain = (string) preg_replace('/<a[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/su', '$2 ($1)', $html);
        $plain = strip_tags(str_replace(['<br>', '</p>'], "\n", $plain));

        $entry = '[' . date('c') . '] To: ' . $to . ' | Subject: ' . $subject . "\n"
            . ($extraHeaders !== [] ? implode("\n", $extraHeaders) . "\n" : '')
            . $plain . "\n"
            . str_repeat('-', 60) . "\n";

        return @file_put_contents($dir . '/mail.log', $entry, FILE_APPEND | LOCK_EX) !== false;
    }

    /** @param list<string> $extraHeaders */
    private static function sendNative(string $to, string $subject, string $html, array $extraHeaders = []): bool
    {
        $headers = array_merge([
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . self::fromHeader(),
        ], $extraHeaders);

        return @mail($to, self::encodeHeader($subject), $html, implode("\r\n", $headers));
    }

    /** @param list<string> $extraHeaders */
    private static function sendSmtp(string $to, string $subject, string $html, array $extraHeaders = []): bool
    {
        $host = \App\Repositories\SettingsLocator::get()->value('mail.host');
        $port = \App\Repositories\SettingsLocator::get()->number('mail.port', 1, 65535);
        $secure = \App\Repositories\SettingsLocator::get()->value('mail.secure');
        $user = \App\Repositories\SettingsLocator::get()->value('mail.user');
        $pass = \App\Repositories\SettingsLocator::get()->value('mail.pass');

        $prefix = $secure === 'ssl' ? 'ssl://' : 'tcp://';
        $socket = @stream_socket_client(
            $prefix . $host . ':' . $port,
            $errno,
            $errstr,
            self::TIMEOUT,
            STREAM_CLIENT_CONNECT
        );

        if ($socket === false) {
            return false;
        }

        stream_set_timeout($socket, self::TIMEOUT);

        try {
            if (!self::expect($socket, [220])) {
                return false;
            }

            $hostname = Url::appHost() ?: 'localhost';
            self::command($socket, 'EHLO ' . $hostname);
            if (!self::expect($socket, [250])) {
                return false;
            }

            if ($secure === 'tls') {
                self::command($socket, 'STARTTLS');
                if (!self::expect($socket, [220])) {
                    return false;
                }
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    return false;
                }
                self::command($socket, 'EHLO ' . $hostname);
                if (!self::expect($socket, [250])) {
                    return false;
                }
            }

            if ($user !== '') {
                self::command($socket, 'AUTH LOGIN');
                if (!self::expect($socket, [334])) {
                    return false;
                }
                self::command($socket, base64_encode($user));
                if (!self::expect($socket, [334])) {
                    return false;
                }
                self::command($socket, base64_encode($pass));
                if (!self::expect($socket, [235])) {
                    return false;
                }
            }

            $from = self::fromAddress();
            self::command($socket, 'MAIL FROM:<' . $from . '>');
            if (!self::expect($socket, [250])) {
                return false;
            }

            self::command($socket, 'RCPT TO:<' . $to . '>');
            if (!self::expect($socket, [250, 251])) {
                return false;
            }

            self::command($socket, 'DATA');
            if (!self::expect($socket, [354])) {
                return false;
            }

            $extra = '';
            foreach ($extraHeaders as $header) {
                $extra .= $header . "\r\n";
            }

            $data = 'Date: ' . date('r') . "\r\n"
                . 'From: ' . self::fromHeader() . "\r\n"
                . 'To: <' . $to . ">\r\n"
                . 'Subject: ' . self::encodeHeader($subject) . "\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n"
                . $extra
                . "\r\n"
                . preg_replace('/^\./m', '..', $html)
                . "\r\n.";

            fwrite($socket, $data . "\r\n");
            if (!self::expect($socket, [250])) {
                return false;
            }

            self::command($socket, 'QUIT');

            return true;
        } finally {
            @fclose($socket);
        }
    }

    private static function fromHeader(): string
    {
        $name = \App\Repositories\SettingsLocator::get()->value('mail.from_name');
        $email = self::fromAddress();

        return $name !== ''
            ? self::encodeHeader($name) . ' <' . $email . '>'
            : '<' . $email . '>';
    }

    private static function encodeHeader(string $value): string
    {
        // CR и LF в заголовке позволяют дописать чужие поля (Bcc и подобные).
        $value = str_replace(["\r", "\n"], '', $value);

        return preg_match('/[\x80-\xFF]/', $value)
            ? '=?UTF-8?B?' . base64_encode($value) . '?='
            : $value;
    }

    /** @param resource $socket */
    private static function command($socket, string $command): void
    {
        fwrite($socket, $command . "\r\n");
    }

    /**
     * @param resource $socket
     * @param int[] $codes
     */
    private static function expect($socket, array $codes): bool
    {
        $response = '';

        while (($line = fgets($socket, 512)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }

        return in_array((int) substr($response, 0, 3), $codes, true);
    }
}
