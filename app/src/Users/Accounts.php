<?php
declare(strict_types=1);

namespace App\Users;

final class Accounts
{
    public const LOCAL_RE = '/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/D';

    public const MAX_EMAIL = 100;

    public const BASE_RESERVED = [
        'admin', 'administrator', 'hostmaster', 'postmaster', 'webmaster',
        'abuse', 'security', 'noc', 'root', 'ssl-admin', 'nobody', 'daemon', 'mailer-daemon', 'mailerdaemon',
        'noreply', 'no-reply', 'donotreply', 'do-not-reply', 'bounce', 'bounces', 'dmarc', 'dmarc-reports',
        'www', 'ftp', 'news', 'usenet', 'uucp', 'autoconfig', 'autodiscover', 'mta-sts', 'webmail', 'system',
        'admin-*', 'admin.*', 'admin_*', 'administrator-*', 'administrator.*',
        'owner-*', '*-owner', '*-request', '*-bounces',
    ];

    public const DEFAULT_EXTRA = 'info,support,contact,sales,marketing,billing,privacy,legal,press,jobs,help,office,'
        . 'mail,team,service,services,staff,owner,moderator,helpdesk,server,kontakt,pomoc,biuro,administracja,'
        . 'administracja-*,moderacja,redakcja,rekrutacja,serwer,poczta,konto,konta,platnosci,faktury,forum,tracker,files,media';

    public static function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    public static function validLocal(string $local): bool
    {
        return preg_match(self::LOCAL_RE, $local) === 1 && !str_contains($local, '..');
    }

    /** @param string[] $domains */
    public static function addressProblem(string $local, string $domain, array $domains): ?string
    {
        return match (true) {
            !self::validLocal($local) => 'bad_chars',
            !in_array($domain, $domains, true) => 'bad_domain',
            strlen($local . '@' . $domain) > self::MAX_EMAIL || filter_var($local . '@' . $domain, FILTER_VALIDATE_EMAIL) === false => 'too_long',
            default => null,
        };
    }

    /** @return string[] */
    public static function parseList(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
            if (preg_match('/^[a-z0-9*._-]{1,64}$/', $item) === 1) {
                $out[$item] = true;
            }
            if (count($out) >= 300) {
                break;
            }
        }
        return array_keys($out);
    }

    public static function isReserved(string $local, ?string $configured): bool
    {
        return self::reservedBy($local, $configured) !== null;
    }

    /** @return array{0:string,1:string}|null */
    public static function reservedBy(string $local, ?string $configured): ?array
    {
        $lists = ['base' => self::BASE_RESERVED, 'list' => self::parseList($configured ?? self::DEFAULT_EXTRA)];
        foreach ($lists as $which => $patterns) {
            foreach ($patterns as $p) {
                if ($p === $local) {
                    return [$which, $p];
                }
                if (str_contains($p, '*')) {
                    $re = '/^' . str_replace('\*', '.*', preg_quote($p, '/')) . '$/D';
                    if (preg_match($re, $local) === 1) {
                        return [$which, $p];
                    }
                }
            }
        }
        return null;
    }

    public static function listContains(string $destination, string $email): bool
    {
        foreach (preg_split('/[\s,]+/', strtolower($destination), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if ($token === $email) {
                return true;
            }
        }
        return false;
    }
}
