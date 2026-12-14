<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\Settings;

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
        return match (Settings::value('mail.transport')) {
            'smtp' => Settings::value('mail.host') !== '' && Settings::value('mail.from') !== '',
            'mail' => Settings::value('mail.from') !== '',
            'log' => true,
            default => false,
        };
    }

    public static function fromAddress(): string
    {
        $from = Settings::value('mail.from');

        return $from !== '' ? $from : 'no-reply@' . (parse_url((string) (getenv('APP_URL') ?: ''), PHP_URL_HOST) ?: 'localhost');
    }

    /**
     * Отправить письмо. Возвращает false при ошибке транспорта.
     */
    public static function send(string $to, string $subject, string $html): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return match (Settings::value('mail.transport')) {
            'smtp' => self::sendSmtp($to, $subject, $html),
            'mail' => self::sendNative($to, $subject, $html),
            'log' => self::writeLog($to, $subject, $html),
            default => false,
        };
    }

    /** Записать письмо в storage/logs/mail.log — режим разработки. */
    private static function writeLog(string $to, string $subject, string $html): bool
    {
        $dir = dirname(__DIR__, 3) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $plain = (string) preg_replace('/<a[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/su', '$2 ($1)', $html);
        $plain = strip_tags(str_replace(['<br>', '</p>'], "\n", $plain));

        $entry = '[' . date('c') . '] To: ' . $to . ' | Subject: ' . $subject . "\n"
            . $plain . "\n"
            . str_repeat('-', 60) . "\n";

        return @file_put_contents($dir . '/mail.log', $entry, FILE_APPEND | LOCK_EX) !== false;
    }

    private static function sendNative(string $to, string $subject, string $html): bool
    {
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . self::fromHeader(),
        ];

        return @mail($to, self::encodeHeader($subject), $html, implode("\r\n", $headers));
    }

    private static function sendSmtp(string $to, string $subject, string $html): bool
    {
        $host = Settings::value('mail.host');
        $port = Settings::number('mail.port', 1, 65535);
        $secure = Settings::value('mail.secure');
        $user = Settings::value('mail.user');
        $pass = Settings::value('mail.pass');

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

            $hostname = (string) (parse_url((string) (getenv('APP_URL') ?: ''), PHP_URL_HOST) ?: 'localhost');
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

            $data = 'Date: ' . date('r') . "\r\n"
                . 'From: ' . self::fromHeader() . "\r\n"
                . 'To: <' . $to . ">\r\n"
                . 'Subject: ' . self::encodeHeader($subject) . "\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n"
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
        $name = Settings::value('mail.from_name');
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
