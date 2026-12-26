#!/usr/bin/php
<?php
declare(strict_types=1);

// mailpanel-f2b-apply: takes the panel's proposal of /etc/fail2ban/jail.local on standard input, accepts it only when
// nothing but the values of the options edited in the panel differs, writes it, tests it and reloads Fail2Ban.
// `mailpanel-f2b-apply --selftest` rewrites the file with its own content and changes nothing.
//
// Exit codes and the first words of the answer (the panel relies on both):
//   0  "unchanged" or "saved and reloaded (N changes)"
//   1  "refused: [SECTION] OPTION = VALUE (reason)" or "refused: reason"; the file is as it was
//   2  "saved and checked, but the reload failed: ..."
//   3  "FAILED: ..."; the file could not be written, the message says what is in it now
//   4  "read-only: ..."; PHP-FPM has no ReadWritePaths for the file
//   5  "replaced: ..."; another program put a new file in its place, PHP-FPM needs a restart
//
// Never write it with a rename: PHP-FPM sees the file through a bind mount, and a new file in its place cuts the panel off.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

defined('LIVE') || define('LIVE', '/etc/fail2ban/jail.local');
defined('BAK') || define('BAK', '/var/backups/mailpanel-f2b');
defined('F2B') || define('F2B', '/usr/bin/fail2ban-client');
defined('SYSTEMCTL') || define('SYSTEMCTL', '/usr/bin/systemctl');
defined('CGROUP') || define('CGROUP', '/proc/self/cgroup');
defined('KEEP_BACKUPS') || define('KEEP_BACKUPS', 30);
const MAX_BYTES   = 65536;
const MIN_SECONDS = 60;
const MAX_SECONDS = 31536000;
const MAX_RETRY   = 100;

const ALLOWED = [
    'DEFAULT'          => ['findtime', 'bantime', 'bantime.maxtime', 'maxretry', 'bantime.factor', 'bantime.increment', 'ignoreip'],
    'mailpanel-portal' => ['enabled', 'findtime', 'maxretry', 'bantime'],
    'dovecot'          => ['enabled', 'findtime', 'maxretry', 'bantime'],
    'postfix-sasl'     => ['enabled', 'findtime', 'maxretry', 'bantime'],
    'recidive'         => ['enabled', 'findtime', 'maxretry', 'bantime'],
];

function say(string $m): void
{
    fwrite(STDOUT, $m . "\n");
}

function refuse(string $m): never
{
    say("refused: $m");
    exit(1);
}

function fail(string $m): never
{
    say("FAILED: $m");
    exit(3);
}

function ipOk(string $t): bool
{
    if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD', $t) === 1) {
        return true;
    }
    $p = explode('/', $t, 2);
    if (!filter_var($p[0], FILTER_VALIDATE_IP)) {
        return false;
    }
    if (!isset($p[1])) {
        return true;
    }
    $v6 = str_contains($p[0], ':');
    return ctype_digit($p[1]) && strlen($p[1]) <= 3 && (int) $p[1] <= ($v6 ? 128 : 32) && (int) $p[1] >= ($v6 ? 32 : 8);
}

function seconds(string $v): ?int
{
    if (preg_match('/^\d{1,9}$/D', $v) === 1) {
        return (int) $v;
    }
    if (preg_match('/^(\d{1,6}[smhdw])+$/D', $v) !== 1) {
        return null;
    }
    preg_match_all('/(\d{1,6})([smhdw])/', $v, $m, PREG_SET_ORDER);
    $unit = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800];
    $s = 0;
    foreach ($m as $part) {
        $s += (int) $part[1] * $unit[$part[2]];
    }
    return $s;
}

function truth(string $v): string
{
    return in_array(strtolower($v), ['1', 'on', 'true', 'yes'], true) ? 'true' : 'false';
}

/** @return string[] */
function words(string $v): array
{
    return preg_split('/[\s,]+/', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

/**
 * @param string[] $present entries of ignoreip that are in the file already
 * @return ?string why the value is not accepted
 */
function objection(string $option, string $v, array $present): ?string
{
    switch ($option) {
        case 'enabled':
        case 'bantime.increment':
            return in_array($v, ['true', 'false'], true) ? null : 'true or false';
        case 'maxretry':
            return preg_match('/^\d{1,6}$/D', $v) === 1 && (int) $v >= 1 && (int) $v <= MAX_RETRY ? null : 'a number from 1 to ' . MAX_RETRY;
        case 'bantime.factor':
            return preg_match('/^\d{1,3}(\.\d{1,3})?$/D', $v) === 1 && (float) $v >= 1.0 && (float) $v <= 10.0 ? null : 'a number from 1 to 10';
        case 'ignoreip':
            $list = words($v);
            if ($list === [] || count($list) > 200) {
                return 'from 1 to 200 addresses';
            }
            foreach ($list as $t) {
                if (!in_array($t, $present, true) && !ipOk($t)) {
                    return "$t is not an address, a network no broader than /8 (IPv6: /32) or a host name";
                }
            }
            return null;
        default:
            if ($option === 'bantime' && $v === '-1') {
                return null;
            }
            $s = seconds($v);
            return $s !== null && $s >= MIN_SECONDS && $s <= MAX_SECONDS ? null : 'a time from 60 seconds to 365 days, like 600, 10m or 1h30m';
    }
}

/** @return string[] */
function splitLines(string $s): array
{
    $s = str_replace("\r\n", "\n", $s);
    if (str_ends_with($s, "\n")) {
        $s = substr($s, 0, -1);
    }
    return explode("\n", $s);
}

/** @return ?array{0:string,1:string} */
function parseOption(string $line): ?array
{
    if (preg_match('/^\s*([A-Za-z0-9_.]+)\s*=\s*(.*?)\s*$/', $line, $m) !== 1) {
        return null;
    }
    return [$m[1], (string) preg_replace('/\s+/', ' ', $m[2])];
}

/**
 * Writes the new content before cutting the file to its length, so that it is never empty.
 *
 * @param resource $fh
 */
function writeInPlace($fh, string $content): void
{
    if (fseek($fh, 0) !== 0) {
        throw new RuntimeException('fseek failed');
    }
    $len = strlen($content);
    $off = 0;
    while ($off < $len) {
        $w = fwrite($fh, substr($content, $off));
        if ($w === false || $w === 0) {
            throw new RuntimeException("write stopped after $off of $len bytes");
        }
        $off += $w;
    }
    if (!fflush($fh) || !ftruncate($fh, $len) || !fflush($fh)) {
        throw new RuntimeException('the file could not be cut to its new length');
    }
    if (!fsync($fh)) {
        throw new RuntimeException('fsync failed');
    }
}

/** @param resource $fh */
function readsBack($fh, string $content): bool
{
    clearstatcache(true, LIVE);
    if (@filesize(LIVE) !== strlen($content) || fseek($fh, 0) !== 0) {
        return false;
    }
    return stream_get_contents($fh) === $content;
}

/** @return array{0:int,1:string} */
function run(string $cmd): array
{
    $out  = [];
    $code = 0;
    exec((@is_executable('/usr/bin/timeout') ? '/usr/bin/timeout 120 ' : '') . $cmd . ' 2>&1', $out, $code);
    return [$code, trim(implode(' ', array_slice($out, -3)))];
}

function whyReadOnly(): never
{
    $unit  = preg_match('~/([A-Za-z0-9@:_.-]+\.service)\s*$~', (string) @file_get_contents(CGROUP), $m) === 1 ? $m[1] : '';
    $paths = $unit === '' ? '' : run(SYSTEMCTL . ' show -p ReadWritePaths --value -- ' . escapeshellarg($unit))[1];
    if (in_array(LIVE, array_map(static fn(string $p): string => ltrim($p, '-+'), words($paths)), true)) {
        say("replaced: another program put a new file in place of " . LIVE . "; run: systemctl restart $unit");
        exit(5);
    }
    say('read-only: ' . LIVE . ' is not in ReadWritePaths of ' . ($unit !== '' ? $unit : 'PHP-FPM'));
    exit(4);
}

/** @return resource */
function openLive()
{
    clearstatcache(true, LIVE);
    if (!is_file(LIVE) || is_link(LIVE)) {
        refuse(LIVE . ' does not exist or is a symbolic link');
    }
    $fh = @fopen(LIVE, 'c+');
    if ($fh === false) {
        $why = (string) (error_get_last()['message'] ?? '');
        if (str_contains($why, 'Read-only file system')) {
            whyReadOnly();
        }
        fail('cannot open ' . LIVE . ' for writing: ' . trim((string) strrchr($why, ':'), ': ') . '; nothing changed');
    }
    for ($i = 0; $i < 20; $i++) {
        if (flock($fh, LOCK_EX | LOCK_NB)) {
            return $fh;
        }
        usleep(500000);
    }
    refuse('another change of jail.local is in progress');
}

/** @param resource $fh */
function rootOwned($fh): bool
{
    $st = fstat($fh);
    return $st !== false && $st['uid'] === 0 && ($st['mode'] & 0022) === 0;
}

/** @param resource $fh */
function checkOwnership($fh): void
{
    if (PHP_OS_FAMILY === 'Windows' || rootOwned($fh)) {
        return;
    }
    @chown(LIVE, 'root') && @chgrp(LIVE, 'root') && @chmod(LIVE, 0644);
    if (!rootOwned($fh)) {
        refuse(LIVE . ' does not belong to root or others may write to it');
    }
}

function backupDir(): void
{
    if (!is_dir(BAK) && !@mkdir(BAK, 0700, true)) {
        refuse('cannot create the backup directory ' . BAK);
    }
}

if (($argv[1] ?? '') === '--selftest') {
    $fh = openLive();
    checkOwnership($fh);
    $cur = stream_get_contents($fh);
    if ($cur === false || $cur === '') {
        refuse('cannot read ' . LIVE);
    }
    try {
        writeInPlace($fh, $cur);
    } catch (RuntimeException $e) {
        fail('writing ' . LIVE . ' does not work: ' . $e->getMessage());
    }
    if (!readsBack($fh, $cur)) {
        fail(LIVE . ' differs after writing its own content');
    }
    backupDir();
    $probe = BAK . '/.selftest-' . getmypid();
    if (@file_put_contents($probe, 'x') !== 1 || !@unlink($probe)) {
        refuse(BAK . ' is not writable');
    }
    say('selftest ok');
    exit(0);
}

$in = stream_get_contents(STDIN, MAX_BYTES + 1);
if ($in === false || $in === '') {
    refuse('empty proposal (it is expected on standard input)');
}
if (strlen($in) > MAX_BYTES) {
    refuse('the proposal is too large');
}
if (str_contains($in, "\0")) {
    refuse('the proposal contains a NUL byte');
}

$fh = openLive();
checkOwnership($fh);
$curRaw = stream_get_contents($fh);
if ($curRaw === false) {
    refuse('cannot read ' . LIVE);
}
$cur = splitLines($curRaw);
$new = splitLines($in);
if (count($cur) !== count($new)) {
    refuse('the number of lines changed');
}

$section = '';
$changed = 0;
foreach ($cur as $i => $old) {
    $line = $new[$i];
    $n    = $i + 1;
    if (preg_match('/^\s*\[([^\]]+)\]/', $old, $m) === 1) {
        $section = trim($m[1]);
        if ($line !== $old) {
            refuse("the section header in line $n changed");
        }
        continue;
    }
    if ($line === $old) {
        continue;
    }
    if (preg_match('/^\s*\[/', $line) === 1) {
        refuse("a new section header in line $n");
    }
    $was = parseOption($old);
    $is  = parseOption($line);
    if ($was !== null && $was === $is) {
        $new[$i] = $old;
        continue;
    }
    if ($was === null || $is === null || $was[0] !== $is[0] || preg_match('/^[A-Za-z0-9_.]+ = \S/', $line) !== 1) {
        refuse("line $n is not the same option in the form 'option = value'");
    }
    [$option, $value] = $is;
    $where = "[$section] $option = " . substr($value, 0, 100);
    if (!in_array($option, ALLOWED[$section] ?? [], true)) {
        refuse("$where (the panel does not edit this option)");
    }
    if (strlen($value) > 2000) {
        refuse("$where (too long)");
    }
    $present = [];
    if ($option === 'ignoreip') {
        $present = words($was[1]);
        for ($k = $i + 1; isset($cur[$k]) && preg_match('/^\s+[^\s#;]/', $cur[$k]) === 1; $k++) {
            $present = array_merge($present, words($cur[$k]));
        }
    }
    $why = objection($option, $value, $present);
    if ($why !== null) {
        refuse("$where ($why)");
    }
    if (in_array($option, ['enabled', 'bantime.increment'], true) && truth($was[1]) === $value) {
        $new[$i] = $old;
        continue;
    }
    $changed++;
}
if ($changed === 0) {
    say('unchanged');
    exit(0);
}

backupDir();
$bak = BAK . '/jail.local.' . date('YmdHis') . '-' . getmypid();
if (@file_put_contents($bak, $curRaw) !== strlen($curRaw)
    || (!@chmod($bak, 0600) && PHP_OS_FAMILY !== 'Windows')
    || @file_get_contents($bak) !== $curRaw) {
    @unlink($bak);
    refuse('cannot write the backup ' . $bak);
}
$kept = glob(BAK . '/jail.local.*') ?: [];
sort($kept);
foreach (array_slice($kept, 0, max(0, count($kept) - (int) KEEP_BACKUPS)) as $stale) {
    @unlink($stale);
}

$restore = static function () use ($fh, $curRaw, $bak): void {
    try {
        writeInPlace($fh, $curRaw);
    } catch (RuntimeException $e) {
        fail('COULD NOT RESTORE ' . LIVE . ' (' . $e->getMessage() . '); the original is in ' . $bak);
    }
    if (!readsBack($fh, $curRaw)) {
        fail(LIVE . ' differs from the original after the restore; the original is in ' . $bak);
    }
};

$newRaw = implode("\n", $new) . "\n";
try {
    writeInPlace($fh, $newRaw);
    $why = readsBack($fh, $newRaw) ? null : 'the file does not contain what was written';
} catch (RuntimeException $e) {
    $why = $e->getMessage();
}
if ($why !== null) {
    $restore();
    fail('writing ' . LIVE . " failed ($why); the previous content was restored");
}

[$rc, $out] = run(F2B . ' -t');
if ($rc !== 0) {
    $restore();
    refuse('Fail2Ban rejected the configuration, the previous one was restored: ' . $out);
}
[$rc, $out] = run(F2B . ' reload');
if ($rc !== 0) {
    say('saved and checked, but the reload failed: ' . $out);
    exit(2);
}
say("saved and reloaded ($changed changes)");
exit(0);
