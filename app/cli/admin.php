<?php
declare(strict_types=1);

// Way in when the panel does not let you in; run it as the user of the panel's PHP pool:
//   sudo -u mailweb php /var/www/roundcube/app/cli/admin.php list
//   ... password ADDRESS [-]   a new password: drawn and shown once, or with "-" read from standard input
//   ... code-off ADDRESS       signing in without the code from the phone
//   ... unban IP               lifts the ban of an address in the portal and in Fail2Ban
// Exit codes: 0 done, 1 not done, 2 wrong arguments.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

use App\Admin\AdminAccounts;
use App\I18n\Lang;
use App\Panel\BanHistory;
use App\Panel\BanRepository;
use App\Panel\TempBans;
use App\Security\Password;
use App\Support\Database;
use App\Support\Ip;
use App\System\Fail2ban;
use App\Users\Accounts;

use function App\I18n\t;

function fail(string $text, int $code = 1): never
{
    fwrite(STDERR, $text . "\n");
    exit($code);
}

function typedPassword(string $question): string
{
    static $terminal = null;
    $terminal ??= PHP_OS_FAMILY !== 'Windows' && stream_isatty(STDIN);
    if ($terminal) {
        fwrite(STDERR, $question . ': ');
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($terminal) {
        shell_exec('stty echo');
        fwrite(STDERR, "\n");
    }
    return rtrim((string) $line, "\r\n");
}

[, $command, $subject, $source] = $argv + [1 => '', 2 => '', 3 => ''];

try {
    $pdo    = Database::pdo();
    $admins = new AdminAccounts($pdo);
    Lang::force(Lang::defaultLanguage());

    if ($command === 'list' && $argc === 2) {
        $all = $admins->all();
        foreach ($all as $a) {
            echo $a['email'], "\t", t('cli.last_login'), ' ', $a['last_login'] ?? t('cli.never'), $a['code'] ? "\t" . t('cli.has_code') : '', "\n";
        }
        exit($all === [] ? 1 : 0);
    }

    if ($command === 'unban' && $argc === 3) {
        $bin = Ip::toBin($subject);
        if ($bin === null) {
            fail(t('cli.bad_ip', ['ip' => $subject]), 2);
        }
        $ip     = (string) Ip::toStr($bin);
        $portal = (new BanRepository($pdo))->remove($bin);
        $s = $pdo->prepare('DELETE FROM throttle_events WHERE ip = ?');
        $s->execute([Ip::key($bin)]);
        $firewall = Fail2ban::unbanEverywhere($ip);
        if ($firewall) {
            (new TempBans($pdo))->forget($ip);
        }
        (new BanHistory($pdo))->end($ip, $firewall ? null : BanHistory::PORTAL, 'panel');
        echo t($portal || $s->rowCount() > 0 ? 'cli.portal_free' : 'cli.portal_clean', ['ip' => $ip]), "\n";
        if (!$firewall) {
            fail(t('cli.firewall_failed', ['ip' => $ip]));
        }
        echo t('cli.firewall_free', ['ip' => $ip]), "\n";
        exit(0);
    }

    $email = Accounts::normalize($subject);
    if ($command === 'code-off' && $argc === 3) {
        $off = $admins->codeOff($email);
        if ($off === null) {
            fail(t('cli.unknown_admin', ['email' => $email]));
        }
        echo t($off ? 'cli.code_off' : 'cli.code_was_off', ['email' => $email]), "\n";
        exit(0);
    }

    if ($command === 'password' && ($argc === 3 || ($argc === 4 && $source === '-'))) {
        if (!in_array($email, array_column($admins->all(), 'email'), true)) {
            fail(t('cli.unknown_admin', ['email' => $email]));
        }
        $password = $source === '-' ? typedPassword(t('cli.new_password', ['email' => $email])) : AdminAccounts::randomPassword($email);
        $problem  = Password::problem($password, $email, true);
        if ($problem !== null) {
            fail(Password::problemText($problem, true));
        }
        $admins->save($email, $password);
        echo t('cli.password_set', ['email' => $email]), "\n";
        if ($source !== '-') {
            echo $password, "\n";
        }
        exit(0);
    }
} catch (Throwable $e) {
    fail('RoundControl: ' . $e->getMessage());
}

fail(t('cli.usage'), 2);
