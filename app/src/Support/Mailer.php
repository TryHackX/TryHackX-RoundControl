<?php
declare(strict_types=1);

namespace App\Support;

use Throwable;

final class Mailer
{
    /** @var array<int,array{0:string,1:string,2:string}> */
    private static array $queue = [];
    public static ?\Closure $transport = null;

    public static function later(string $to, string $subject, string $body): void
    {
        if (self::$queue === []) {
            register_shutdown_function([self::class, 'flush']);
        }
        self::$queue[] = [$to, $subject, $body];
    }

    public static function flush(): void
    {
        if (self::$queue === []) {
            return;
        }
        $queue = self::$queue;
        self::$queue = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        foreach ($queue as [$to, $subject, $body]) {
            if (!self::send($to, $subject, $body)) {
                error_log('mailpanel: a notice could not be sent');
            }
        }
    }

    public static function send(string $to, string $subject, string $body): bool
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $domain  = substr((string) strrchr($to, '@'), 1);
        $from    = (string) Env::get('NOTIFY_FROM', '');
        $from    = filter_var($from, FILTER_VALIDATE_EMAIL) !== false ? $from : 'postmaster@' . (self::ownDomain() ?: $domain);
        $message = 'From: RoundControl <' . $from . ">\n"
            . 'To: <' . $to . ">\n"
            . 'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B', "\n") . "\n"
            . 'Date: ' . date(DATE_RFC2822) . "\n"
            . "Auto-Submitted: auto-generated\nMIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: base64\n\n"
            . chunk_split(base64_encode(str_replace("\r\n", "\n", $body)), 76, "\n");
        if (self::$transport !== null) {
            return (bool) (self::$transport)($to, $subject, $body, $message);
        }
        if (Env::isDev() || PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
            return false;
        }
        $p = @proc_open(['timeout', '20', '/usr/sbin/sendmail', '-i', '-f', $from, '--', $to],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($p)) {
            return false;
        }
        fwrite($pipes[0], $message);
        fclose($pipes[0]);
        return proc_close($p) === 0;
    }

    private static function ownDomain(): string
    {
        try {
            return (string) (Database::pdo()->query('SELECT name FROM virtual_domains ORDER BY id LIMIT 1')->fetchColumn() ?: '');
        } catch (Throwable) {
            return '';
        }
    }
}
