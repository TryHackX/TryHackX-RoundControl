#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Settings of TryHackX RoundControl: writes .env and adds the first administrator. install.sh runs it; by hand, as root:
 *   php install.php [--lang=en|pl] [--dir=ROUNDCUBE] [--user=PHP_USER] [--yes]
 *   php install.php --update [KEY=VALUE ...] [--dry-run] [--dir=ROUNDCUBE] [--user=PHP_USER]
 * PANEL_DB_PASS and ADMIN_EMAIL in the environment answer the questions about them.
 * Exit codes: 0 done, 1 not done, 2 wrong arguments.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This installer runs only from the command line (php install.php).\n");
}

// catalogue:begin
$TXT = [
    'en' => [
        'usage'            => "Usage: php install.php [--lang=en|pl] [--dir=ROUNDCUBE] [--user=PHP_USER] [--yes]\n       php install.php --update [KEY=VALUE ...] [--dry-run] [--dir=ROUNDCUBE] [--user=PHP_USER]\n\n  --dir      the Roundcube directory (default: /var/www/roundcube)\n  --user     the user of the PHP pool that runs the panel (default: mailweb)\n  --yes      no questions: default answers, the administrator from ADMIN_EMAIL\n  --update   changes single settings, for example PANEL_URL=https://panel.example.org\n  --dry-run  with --update: only shows what would change",
        'bad_lang'         => 'Unknown language ":lang". Use --lang=en or --lang=pl.',
        'bad_option'       => 'Unknown option or setting: :what (php install.php --help)',
        'title'            => 'TryHackX RoundControl: settings and the first administrator',
        'php_old'          => 'PHP 8.1 or newer is needed, this is :v.',
        'ext_missing'      => 'PHP extensions are missing: :list (Debian: apt install php-mysql php-mbstring php-curl).',
        'input_ended'      => 'The input ended before every question had an answer, so the installer stops here.',
        'env_target'       => 'Settings file: :path',
        'env_not_rc'       => ':dir is not a Roundcube directory (no program/include/iniset.php). Name it: --dir=/var/www/roundcube',
        'env_exists'       => 'The file exists. Change the settings in it?',
        'env_keep'         => 'The settings stay as they are.',
        'env_none'         => 'There is no settings file yet. Run php install.php first.',
        'env_saved'        => 'Settings saved: :path (0640, group :g)',
        'env_copy'         => 'The previous settings: :path',
        'env_write_failed' => ':path was not written (:e). Run the installer as root.',
        'env_not_readable' => 'The panel would read ":key" differently than it was typed, so nothing was saved. Choose another value.',
        'db_conf'          => 'Database of the mail server',
        'db_host'          => 'Database host (a port after a colon, for example 127.0.0.1:3307)',
        'db_host_bad'      => 'Expected a host name or an address, with a port after a colon if it is not 3306.',
        'db_name'          => 'Database name',
        'db_name_bad'      => 'Letters, digits and _ only.',
        'db_user'          => 'Database account of the panel',
        'db_user_bad'      => 'Letters, digits, dots, - and _ only.',
        'db_pass'          => 'Password of this account',
        'db_pass_keep'     => 'Password of this account (Enter: no change)',
        'tz'               => 'Time zone',
        'tz_bad'           => 'Unknown time zone: :tz (for example Europe/London or UTC).',
        'trusted_note'     => 'Trusted addresses sign in without limits and CAPTCHA, and nobody can ban them. Give only addresses that belong to you for good, for example the address of this server and a fixed address at home.',
        'trusted_now'      => 'You are connected from :ip.',
        'trusted'          => 'Trusted addresses (separated by commas, Enter: none)',
        'trusted_bad'      => 'Not an address or a network: :what',
        'db_connecting'    => 'Connecting to the database…',
        'db_ok'            => 'The connection works.',
        'db_fail'          => 'No connection to the database: :e',
        'db_fail_hint'     => 'Nothing was written. On a new server first run: sudo bash install.sh --only=database',
        'db_none'          => 'The connection names no database.',
        'schema_missing'   => 'The database :db has no tables of the panel. As root: sudo bash install.sh --only=database',
        'ui_lang_q'        => 'Language of the portal and the panel (en/pl)',
        'ui_lang_bad'      => 'Allowed values: en, pl.',
        'ui_lang_saved'    => 'Default language: :name. Visitors can switch, and you can change it in Settings.',
        'ui_lang_failed'   => 'The default language was not saved (:e). You can choose it later in Settings.',
        'admin_q'          => 'Add an administrator of the panel?',
        'admin_known'      => 'Administrators: :list',
        'admin_email'      => 'E-mail address of the administrator',
        'admin_email_bad'  => 'This is not an e-mail address.',
        'admin_pass'       => 'Password (at least 12 characters with an upper-case letter, a digit and a special character)',
        'admin_pass2'      => 'The same password once more',
        'admin_mismatch'   => 'The two passwords differ. Type both again.',
        'admin_ok'         => 'Administrator :email is ready.',
        'admin_generated'  => 'Password of :email, shown only now: :password',
        'admin_failed'     => 'The administrator was not saved: :e',
        'admin_later'      => 'There is no administrator yet: sudo ADMIN_EMAIL=admin@example.org php install.php --yes',
        'domains_list'     => 'Mail domains: :list',
        'domains_none'     => 'There is no mail domain yet: sudo MAIL_DOMAIN=example.org bash install.sh --only=database',
        'done'             => 'The settings are ready.',
        'added'            => 'added :key',
        'changed'          => 'changed :key',
        'yes_no_y'         => 'Y/n',
        'yes_no_n'         => 'y/N',
        'lang_name_en'     => 'English',
        'lang_name_pl'     => 'Polish',
    ],
    'pl' => [
        'usage'            => "Użycie: php install.php [--lang=en|pl] [--dir=ROUNDCUBE] [--user=KONTO_PHP] [--yes]\n        php install.php --update [KLUCZ=WARTOŚĆ ...] [--dry-run] [--dir=ROUNDCUBE] [--user=KONTO_PHP]\n\n  --dir      katalog Roundcube (domyślnie /var/www/roundcube)\n  --user     konto puli PHP, w której działa panel (domyślnie mailweb)\n  --yes      bez pytań: odpowiedzi domyślne, administrator z ADMIN_EMAIL\n  --update   zmienia pojedyncze ustawienia, na przykład PANEL_URL=https://panel.example.org\n  --dry-run  razem z --update: tylko pokazuje, co by się zmieniło",
        'bad_lang'         => 'Nieznany język „:lang”. Użyj --lang=en albo --lang=pl.',
        'bad_option'       => 'Nieznana opcja albo ustawienie: :what (php install.php --help)',
        'title'            => 'TryHackX RoundControl: ustawienia i pierwszy administrator',
        'php_old'          => 'Potrzebne jest PHP 8.1 albo nowsze, tu jest :v.',
        'ext_missing'      => 'Brakuje rozszerzeń PHP: :list (Debian: apt install php-mysql php-mbstring php-curl).',
        'input_ended'      => 'Wejście skończyło się przed odpowiedzią na wszystkie pytania, więc instalator kończy pracę.',
        'env_target'       => 'Plik z ustawieniami: :path',
        'env_not_rc'       => ':dir to nie jest katalog Roundcube (brak program/include/iniset.php). Podaj go: --dir=/var/www/roundcube',
        'env_exists'       => 'Plik już jest. Zmienić ustawienia?',
        'env_keep'         => 'Ustawienia zostają bez zmian.',
        'env_none'         => 'Nie ma jeszcze pliku z ustawieniami. Najpierw uruchom php install.php.',
        'env_saved'        => 'Ustawienia zapisane: :path (0640, grupa :g)',
        'env_copy'         => 'Poprzednie ustawienia: :path',
        'env_write_failed' => 'Nie udało się zapisać :path (:e). Uruchom instalator jako root.',
        'env_not_readable' => 'Panel odczytałby „:key” inaczej, niż zostało wpisane, więc nic nie zapisano. Wybierz inną wartość.',
        'db_conf'          => 'Baza serwera pocztowego',
        'db_host'          => 'Adres bazy (port po dwukropku, na przykład 127.0.0.1:3307)',
        'db_host_bad'      => 'Podaj nazwę albo adres serwera, a po dwukropku port, jeśli jest inny niż 3306.',
        'db_name'          => 'Nazwa bazy',
        'db_name_bad'      => 'Tylko litery, cyfry i _.',
        'db_user'          => 'Konto bazy dla panelu',
        'db_user_bad'      => 'Tylko litery, cyfry, kropki, - i _.',
        'db_pass'          => 'Hasło tego konta',
        'db_pass_keep'     => 'Hasło tego konta (Enter: bez zmian)',
        'tz'               => 'Strefa czasowa',
        'tz_bad'           => 'Nieznana strefa czasowa: :tz (na przykład Europe/Warsaw albo UTC).',
        'trusted_note'     => 'Zaufane adresy logują się bez limitów i bez CAPTCHA, a nikt ich nie zablokuje. Podaj tylko adresy, które są Twoje na stałe, na przykład adres tego serwera i stały adres w domu.',
        'trusted_now'      => 'Łączysz się teraz z adresu :ip.',
        'trusted'          => 'Zaufane adresy (po przecinku, Enter: brak)',
        'trusted_bad'      => 'To nie jest adres ani sieć: :what',
        'db_connecting'    => 'Łączę się z bazą…',
        'db_ok'            => 'Połączenie działa.',
        'db_fail'          => 'Nie ma połączenia z bazą: :e',
        'db_fail_hint'     => 'Niczego nie zapisano. Na nowym serwerze najpierw uruchom: sudo bash install.sh --only=database',
        'db_none'          => 'Połączenie nie podaje nazwy bazy.',
        'schema_missing'   => 'W bazie :db nie ma tabel panelu. Jako root: sudo bash install.sh --only=database',
        'ui_lang_q'        => 'Język portalu i panelu (en/pl)',
        'ui_lang_bad'      => 'Dozwolone wartości: en, pl.',
        'ui_lang_saved'    => 'Język domyślny: :name. Odwiedzający mogą go przełączyć, a Ty możesz go zmienić w Ustawieniach.',
        'ui_lang_failed'   => 'Nie udało się zapisać języka (:e). Wybierzesz go później w Ustawieniach.',
        'admin_q'          => 'Dodać administratora panelu?',
        'admin_known'      => 'Administratorzy: :list',
        'admin_email'      => 'Adres e-mail administratora',
        'admin_email_bad'  => 'To nie jest adres e-mail.',
        'admin_pass'       => 'Hasło (co najmniej 12 znaków, w tym wielka litera, cyfra i znak specjalny)',
        'admin_pass2'      => 'To samo hasło jeszcze raz',
        'admin_mismatch'   => 'Hasła się różnią. Wpisz oba jeszcze raz.',
        'admin_ok'         => 'Administrator :email jest gotowy.',
        'admin_generated'  => 'Hasło dla :email, pokazane tylko teraz: :password',
        'admin_failed'     => 'Nie udało się zapisać administratora: :e',
        'admin_later'      => 'Nie ma jeszcze administratora: sudo ADMIN_EMAIL=admin@example.org php install.php --yes',
        'domains_list'     => 'Domeny pocztowe: :list',
        'domains_none'     => 'Nie ma jeszcze domeny pocztowej: sudo MAIL_DOMAIN=example.org bash install.sh --only=database',
        'done'             => 'Ustawienia są gotowe.',
        'added'            => 'dodane :key',
        'changed'          => 'zmienione :key',
        'yes_no_y'         => 'T/n',
        'yes_no_n'         => 't/N',
        'lang_name_en'     => 'angielski',
        'lang_name_pl'     => 'polski',
    ],
];
// catalogue:end

const SETTINGS = ['APP_TIMEZONE', 'MAIL_HOST', 'WEBMAIL_URL', 'PANEL_URL', 'SCAN_TRUSTED_IPS', 'NOTIFY_FROM', 'LANG_DATA_DIR'];

$LANG = 'en';
define('TERMINAL', stream_isatty(STDIN));
$option = ['lang' => null, 'dir' => '', 'user' => 'mailweb', 'yes' => false, 'update' => false, 'dry-run' => false];
$wishes = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, $TXT['en']['usage'] . "\n");
        exit(0);
    }
    if ($arg === '--dump-catalogue') {
        fwrite(STDOUT, (string) json_encode($TXT, JSON_UNESCAPED_UNICODE) . "\n");
        exit(0);
    }
    if (preg_match('/^--(lang|dir|user)=(.+)$/s', $arg, $m) === 1) {
        $option[$m[1]] = $m[2];
    } elseif (in_array($arg, ['--yes', '--update', '--dry-run'], true)) {
        $option[substr($arg, 2)] = true;
    } elseif (preg_match('/^([A-Z_]+)=([^\r\n]*)$/D', $arg, $m) === 1 && in_array($m[1], SETTINGS, true)) {
        $wishes[$m[1]] = $m[2];
    } else {
        fwrite(STDERR, L('bad_option', ['what' => $arg]) . "\n");
        exit(2);
    }
}
if ($option['lang'] !== null) {
    if (!isset($TXT[$option['lang']])) {
        fwrite(STDERR, L('bad_lang', ['lang' => $option['lang']]) . "\n");
        exit(2);
    }
    $LANG = $option['lang'];
}
if (preg_match('/^[a-z_][a-z0-9_-]{0,30}$/D', $option['user']) !== 1 || ($wishes !== [] && !$option['update'])) {
    fwrite(STDERR, L('bad_option', ['what' => $wishes !== [] ? array_key_first($wishes) : '--user=' . $option['user']]) . "\n");
    exit(2);
}

/** @param array<string,int|string> $p */
function L(string $key, array $p = []): string
{
    global $TXT, $LANG;
    $r = [];
    foreach ($p as $k => $v) {
        $r[':' . $k] = (string) $v;
    }
    return strtr($TXT[$LANG][$key], $r);
}

function out(string $s): void { fwrite(STDOUT, $s . "\n"); }
function ok(string $s): void { out((stream_isatty(STDOUT) ? "\033[32m✓\033[0m " : '✓ ') . $s); }
function err(string $s): void { fwrite(STDERR, (stream_isatty(STDERR) ? "\033[31m$s\033[0m" : $s) . "\n"); }

function stop(string $s): never
{
    err($s);
    exit(1);
}

function readAnswer(bool $hidden = false): string
{
    global $option;
    if ($option['yes']) {
        out('');
        return '';
    }
    $hide = $hidden && PHP_OS_FAMILY !== 'Windows' && TERMINAL;
    if ($hide) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($hide) {
        shell_exec('stty echo');
        out('');
    }
    if ($line === false) {
        out('');
        stop(L('input_ended'));
    }
    return rtrim($line, "\r\n");
}

function ask(string $question, string $default = ''): string
{
    fwrite(STDOUT, $question . ($default !== '' ? " [$default]" : '') . ': ');
    $answer = trim(readAnswer());
    return $answer === '' ? $default : $answer;
}

function askSecret(string $question): string
{
    fwrite(STDOUT, $question . ': ');
    return readAnswer(true);
}

function askYes(string $question, bool $default): bool
{
    $answer = strtolower(ask($question . ' (' . L($default ? 'yes_no_y' : 'yes_no_n') . ')'));
    return $answer === '' ? $default : in_array($answer[0], ['y', 't'], true);
}

/** @param callable(string): bool $good */
function askUntil(string $question, string $default, string $wrong, callable $good): string
{
    global $option;
    while (!$good($value = ask($question, $default))) {
        err(strtr($wrong, [':tz' => $value, ':what' => $value]));
        if ($option['yes']) {
            exit(1);
        }
    }
    return $value;
}

function systemTimezone(): string
{
    $found = [];
    $link  = @readlink('/etc/localtime');
    if (is_string($link) && preg_match('~zoneinfo/(?:posix/|right/)?(.+)$~', $link, $m) === 1) {
        $found[] = $m[1];
    }
    if (@is_file('/etc/timezone')) {
        $found[] = trim((string) @file_get_contents('/etc/timezone'));
    }
    foreach ($found as $zone) {
        if (in_array($zone, DateTimeZone::listIdentifiers(), true)) {
            return $zone;
        }
    }
    return 'UTC';
}

function dsnHost(string $host): ?string
{
    if (preg_match('/^\[([0-9A-Fa-f:.]+)\](?::(\d{1,5}))?$/D', $host, $m) !== 1
        && preg_match('/^([A-Za-z0-9._-]+)(?::(\d{1,5}))?$/D', $host, $m) !== 1) {
        return null;
    }
    $port = (int) ($m[2] ?? 3306);
    return $port < 1 || $port > 65535 ? null : 'host=' . $m[1] . (isset($m[2]) ? ';port=' . $port : '');
}

function badTrusted(string $list): ?string
{
    foreach (preg_split('/[\s,]+/', $list, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
        [$address, $mask] = explode('/', $entry, 2) + [1 => null];
        $bits = strlen((string) @inet_pton($address)) * 8;
        if ($bits === 0 || ($mask !== null && (!ctype_digit($mask) || (int) $mask > $bits || (int) $mask < ($bits === 32 ? 16 : 48)))) {
            return $entry;
        }
    }
    return null;
}

function connectedFrom(): string
{
    if (PHP_OS_FAMILY === 'Windows') {
        return '';
    }
    preg_match('/\(([0-9A-Fa-f:.]+)\)\s*$/', (string) shell_exec('who -m 2>/dev/null'), $m);
    return isset($m[1]) && filter_var($m[1], FILTER_VALIDATE_IP) !== false ? $m[1] : '';
}

/** @param array<string,string> $values */
function withValues(string $text, array $values): string
{
    foreach ($values as $key => $value) {
        $quote = $value !== trim($value) || preg_match('/^(["\']).*\1$/s', $value) === 1 || preg_match('/[;\s]/', $value) === 1;
        $line  = $key . '=' . ($quote ? '"' . $value . '"' : $value);
        $text  = (string) preg_replace_callback('/^[ \t]*' . $key . '[ \t]*=.*$/m', static fn(): string => $line, $text, -1, $n);
        if ($n === 0) {
            $text = ($text === '' ? '' : rtrim($text, "\n") . "\n") . $line . "\n";
        }
    }
    return $text;
}

function loadSettings(string $file): void
{
    global $package;
    require_once $package . '/app/src/Support/Env.php';
    (new ReflectionProperty(App\Support\Env::class, 'loaded'))->setValue(null, false);
    (new ReflectionProperty(App\Support\Env::class, 'vars'))->setValue(null, []);
    App\Support\Env::load($file);
}

function setting(string $key): string
{
    return (string) App\Support\Env::get($key, '');
}

/** @param array<string,string> $values */
function saveSettings(string $path, string $text, array $values, string $user, bool $copy): void
{
    $path   = realpath($path) ?: $path;
    $failed = static fn(): string => L('env_write_failed', ['path' => $path, 'e' => error_get_last()['message'] ?? '?']);
    $rights = is_file($path) ? [fileperms($path) & 0777, fileowner($path), filegroup($path)] : null;
    $mask   = umask(0077);
    if ($copy && $rights !== null) {
        $old = $path . '.bak-' . date('YmdHis');
        if (!@copy($path, $old) || !@chmod($old, 0600)) {
            stop($failed());
        }
        ok(L('env_copy', ['path' => $old]));
    }
    $new = dirname($path) . '/.env.new-' . getmypid();
    if (is_dir($path) || @file_put_contents($new, withValues($text, $values)) === false) {
        @unlink($new);
        stop($failed());
    }
    umask($mask);
    loadSettings($new);
    foreach ($values as $key => $value) {
        if (setting($key) !== $value) {
            @unlink($new);
            stop(L('env_not_readable', ['key' => $key]));
        }
    }
    $root = function_exists('posix_getuid') && posix_getuid() === 0;
    if ($root) {
        $group = posix_getgrnam($user) !== false ? $user : 'www-data';
        chown($new, $rights[1] ?? 0);
        chgrp($new, $rights[2] ?? $group);
    }
    chmod($new, $rights[0] ?? 0640);
    if (!@rename($new, $path)) {
        @unlink($new);
        stop($failed());
    }
}

if (PHP_VERSION_ID < 80100) {
    stop(L('php_old', ['v' => PHP_VERSION]));
}
$missing = array_filter(['pdo_mysql', 'mbstring', 'openssl', 'curl'], static fn(string $e): bool => !extension_loaded($e));
if ($missing !== []) {
    stop(L('ext_missing', ['list' => implode(', ', $missing)]));
}

$package = __DIR__;
$isRoundcube = static fn(string $dir): bool => is_file($dir . '/program/include/iniset.php');
$dir = rtrim((string) $option['dir'], '/');
if ($dir === '') {
    $dir = $isRoundcube(__DIR__) || !$isRoundcube('/var/www/roundcube') ? __DIR__ : '/var/www/roundcube';
}
if (!$isRoundcube($dir)) {
    stop(L('env_not_rc', ['dir' => $dir]));
}
$path  = is_file('/etc/mailpanel/panel.env') ? '/etc/mailpanel/panel.env' : $dir . '/.env';
$known = is_file($path);
if ($known) {
    loadSettings($path);
}

if ($option['update']) {
    if (!$known) {
        stop(L('env_none'));
    }
    if (setting('PANEL_SECRET_KEY') === '') {
        $wishes = ['PANEL_SECRET_KEY' => bin2hex(random_bytes(32))] + $wishes;
    }
    $text  = (string) file_get_contents($path);
    $done  = [];
    $write = [];
    foreach ($wishes as $key => $value) {
        if (setting($key) !== $value) {
            $done[]      = L(preg_match('/^[ \t]*' . $key . '[ \t]*=/m', $text) === 1 ? 'changed' : 'added', ['key' => $key]);
            $write[$key] = $value;
        }
    }
    if ($write !== [] && !$option['dry-run']) {
        saveSettings($path, $text, $write, $option['user'], false);
    }
    if ($done !== []) {
        out(implode(', ', $done));
    }
    exit(0);
}

if ($option['lang'] === null && !$option['yes'] && TERMINAL) {
    $LANG = strtolower(ask('Language / Język (en/pl)', 'en')) === 'pl' ? 'pl' : 'en';   // bilingual question
}
out('');
out(L('title'));
out(L('env_target', ['path' => $path]));

$values = [];
if ($known && !askYes(L('env_exists'), false)) {
    out(L('env_keep'));
    $dsn    = setting('PANEL_DB_DSN');
    $dbUser = setting('PANEL_DB_USER');
    $dbPass = setting('PANEL_DB_PASS');
} else {
    preg_match('/host=([^;]+)(?:;port=(\d+))?/', $known ? setting('PANEL_DB_DSN') : '', $h);
    preg_match('/dbname=([^;]+)/', $known ? setting('PANEL_DB_DSN') : '', $n);
    out(L('db_conf'));
    $host   = askUntil(L('db_host'), isset($h[1]) ? $h[1] . (isset($h[2]) ? ':' . $h[2] : '') : '127.0.0.1', L('db_host_bad'), static fn(string $v): bool => dsnHost($v) !== null);
    $name   = askUntil(L('db_name'), $n[1] ?? 'mailserver', L('db_name_bad'), static fn(string $v): bool => preg_match('/^[A-Za-z0-9_]{1,64}$/D', $v) === 1);
    $dbUser = askUntil(L('db_user'), $known ? setting('PANEL_DB_USER') : 'mailpanel', L('db_user_bad'), static fn(string $v): bool => preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $v) === 1);
    $dbPass = (string) getenv('PANEL_DB_PASS');
    if ($dbPass === '') {
        $dbPass = askSecret(L($known ? 'db_pass_keep' : 'db_pass'));
        $dbPass = $dbPass === '' && $known ? setting('PANEL_DB_PASS') : $dbPass;
    }
    $zone = askUntil(L('tz'), $known && setting('APP_TIMEZONE') !== '' ? setting('APP_TIMEZONE') : systemTimezone(), L('tz_bad', ['tz' => ':tz']),
        static fn(string $v): bool => in_array($v, DateTimeZone::listIdentifiers(), true));
    out(L('trusted_note'));
    $from = connectedFrom();
    if ($from !== '') {
        out(L('trusted_now', ['ip' => $from]));
    }
    $trusted = askUntil(L('trusted'), $known ? setting('SCAN_TRUSTED_IPS') : '', L('trusted_bad', ['what' => ':what']), static fn(string $v): bool => badTrusted($v) === null);

    $dsn    = 'mysql:' . dsnHost($host) . ";dbname=$name;charset=utf8mb4";
    $values = ['APP_ENV' => $known && setting('APP_ENV') !== '' ? setting('APP_ENV') : 'prod', 'APP_TIMEZONE' => $zone, 'PANEL_DB_DSN' => $dsn, 'PANEL_DB_USER' => $dbUser,
               'PANEL_DB_PASS' => $dbPass, 'SCAN_TRUSTED_IPS' => $trusted];
}
if (!$known || setting('PANEL_SECRET_KEY') === '') {
    $values['PANEL_SECRET_KEY'] = bin2hex(random_bytes(32));
}

out(L('db_connecting'));
try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
} catch (Throwable $e) {
    err(L('db_fail', ['e' => $e->getMessage()]));
    stop(L('db_fail_hint'));
}
ok(L('db_ok'));
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($dbName === '') {
    stop(L('db_none'));
}
$tables = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME IN ('app_settings', 'panel_admins', 'pending_accounts', 'virtual_domains')")->fetchColumn();
if ((int) $tables !== 4) {
    stop(L('schema_missing', ['db' => $dbName]));
}

if ($values !== []) {
    saveSettings($path, $known ? (string) file_get_contents($path) : '', $values, $option['user'], true);
    $group = function_exists('posix_getgrgid') ? (posix_getgrgid((int) filegroup($path))['name'] ?? '?') : '?';
    ok(L('env_saved', ['path' => $path, 'g' => $group]));
}
loadSettings($path);
require $package . '/app/bootstrap.php';
App\I18n\Lang::force($LANG);

try {
    $cur = $pdo->query("SELECT v FROM app_settings WHERE k = 'default_language'")->fetchColumn();
    $uiDefault = in_array($cur, ['en', 'pl'], true) ? (string) $cur : 'en';
    $ui = askUntil(L('ui_lang_q'), $uiDefault, L('ui_lang_bad'), static fn(string $v): bool => in_array(strtolower($v), ['en', 'pl'], true));
    $pdo->prepare("INSERT INTO app_settings (k, v) VALUES ('default_language', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([strtolower($ui)]);
    ok(L('ui_lang_saved', ['name' => L('lang_name_' . strtolower($ui))]));
} catch (Throwable $e) {
    err(L('ui_lang_failed', ['e' => $e->getMessage()]));
}

$accounts = new App\Admin\AdminAccounts(App\Support\Database::pdo());
$admins   = array_column($accounts->all(), 'email');
if ($admins !== []) {
    out(L('admin_known', ['list' => implode(', ', $admins)]));
}
$email = strtolower(trim((string) getenv('ADMIN_EMAIL')));
if ($option['yes'] && $email === '') {
    if ($admins === []) {
        err(L('admin_later'));
    }
} elseif ($option['yes'] ? !in_array($email, $admins, true) : askYes(L('admin_q'), $admins === [])) {
    $good = static fn(string $v): bool => filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
    if ($option['yes'] && !$good($email)) {
        stop(L('admin_email_bad'));
    }
    $email    = $option['yes'] ? $email : strtolower(askUntil(L('admin_email'), $good($email) ? $email : '', L('admin_email_bad'), $good));
    $password = '';
    while (!$option['yes']) {
        $password = askSecret(L('admin_pass'));
        $problem  = App\Security\Password::problem($password, $email, true);
        if ($problem !== null) {
            err(App\Security\Password::problemText($problem, true));
        } elseif (askSecret(L('admin_pass2')) !== $password) {
            err(L('admin_mismatch'));
        } else {
            break;
        }
    }
    try {
        $password = $option['yes'] ? App\Admin\AdminAccounts::randomPassword($email) : $password;
        $accounts->save($email, $password);
        ok(L('admin_ok', ['email' => $email]));
        if ($option['yes']) {
            out(L('admin_generated', ['email' => $email, 'password' => $password]));
        }
    } catch (Throwable $e) {
        stop(L('admin_failed', ['e' => $e->getMessage()]));
    }
}

$domains = $pdo->query('SELECT name FROM virtual_domains ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
out($domains === [] ? L('domains_none') : L('domains_list', ['list' => implode(', ', $domains)]));
ok(L('done'));
