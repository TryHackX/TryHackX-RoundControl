<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const CHECKS = 78;

// installer/lib.sh as install.sh loads it, with every directory of the system moved into the scratch directory. Owners and
// modes need root, so rights() answers with what is asked for; the trials on a real Debian check them.
$bash = needBash(CHECKS);
$dir  = tmpDir('lib');
$T    = posix($dir);
$R    = posix(ROOT);
foreach (['etc', 'bin', 'run'] as $d) {
    mkdir("$dir/$d");
}
$load = <<<'SH'
set -uo pipefail
. "$R/installer/lib.sh"
ETC="$T/etc"; RUN="$T/run"; BACKUP_ROOT="$T/backups"; SRC="$R"
chown() { :; }; chmod() { :; }
rights() { [ -e "$1" ] && printf '%s %s %s' "${mode:-644}" "${owner:-root}" "${group:-root}"; }
export PATH="$T/bin:$PATH"

SH;
$sh = static fn(string $body, string $stdin = '', array $env = []): array
    => runProc([$bash, '-c', $load . $body], $stdin, ['T' => $T, 'R' => $R, 'MSYS2_ARG_CONV_EXCL' => '*'] + $env);
$read = static fn(string $f): string => is_file("$dir/$f") ? (string) file_get_contents("$dir/$f") : '';

group('install.sh: options');
$install = static fn(string ...$args): array => runProc([$bash, "$R/install.sh", ...$args]);
[$rc, $list] = $install('--list');
preg_match_all('/^([a-z0-9]+) +\S/m', $list, $m);
$sections = $m[1];
ok($rc === 0 && count($sections) >= 16, '--list names every section: ' . implode(' ', $sections));
$code = implode("\n", array_map(static fn(string $f): string => (string) file_get_contents($f), glob(ROOT . '/installer/*.sh') ?: []));
preg_match_all('/^section_([a-z0-9]+)\(\) \{$/m', $code, $m);
$have = $m[1];
sort($have);
$want = $sections;
sort($want);
eq($have, $want, 'every name has its function, and there is no function without a name');
[$rc, $out] = $install('--only=php,nothing');
ok($rc === 2 && str_contains($out, "no section 'nothing'"), '--only with an unknown name: exit 2');
[$rc, $out] = $install('--everything');
ok($rc === 2 && str_contains($out, 'Unknown option'), 'an unknown option: exit 2');
[$rc, $out] = $install('--help');
ok($rc === 0 && !in_array(false, array_map(static fn(string $o): bool => str_contains($out, $o),
    ['--list', '--only=', '--skip=', '--yes', '--dry-run', 'RC_DIR', 'PANEL_USER', 'PHP_VER', 'MAIL_DOMAIN', 'MAIL_HOST', 'PANEL_HOST', 'ADMIN_EMAIL', 'undo.sh']), true), '--help explains every option and variable');
if (PHP_OS_FAMILY !== 'Windows' && !isRoot()) {
    [$rc, $out] = $install('--yes');
    ok($rc === 1 && str_contains($out, 'as root'), 'not root: stops before anything');
} else {
    skip('needs an ordinary user of Linux', 1);
}

group('installer/lib.sh: secrets and settings from files are text, never code');
foreach (['0123456789abcdef0123456789abcdef', 'aB3._~+-aB3._~+-aB3', str_repeat('a', 128)] as $good) {
    eq($sh('valid_secret "$V"', '', ['V' => $good])[0], 0, "valid_secret accepts [$good]");
}
foreach (["x';\\! id #xxxxxxxxxxxxxxxx", 'short', str_repeat('a', 129), 'abc def abc def abc def', 'a/b/c/d/e/f/g/h/i/j/k', 'a&b&c&d&e&f&g&h&i&j&k', 'a\\b\\c\\d\\e\\f\\g\\h\\i',
          '$(id)$(id)$(id)$(id)', "abc\ndef012345678901234", '', 'a"b"c"d"e"f"g"h"i"j"'] as $bad) {
    ok($sh('valid_secret "$V"', '', ['V' => $bad])[0] !== 0, 'valid_secret refuses [' . $bad . ']');
}
$kv = static fn(string $file, string $key): array => $sh("file_kv \"\$T/$file\" $key");
putFile("$dir/a.cf", "# comment password = no\nuser = mailuser\r\npassword = \"s3cretvalue0123456789\"\r\nhosts = 127.0.0.1\n");
eq(array_slice($kv('a.cf', 'password'), 0, 2), [0, 's3cretvalue0123456789'], 'file_kv: a value in quotes, CRLF, a comment with the same word');
eq(array_slice($kv('a.cf', 'user'), 0, 2), [0, 'mailuser'], 'file_kv: a value without quotes, CRLF taken off');
ok($kv('a.cf', 'nokey')[0] !== 0, 'file_kv: no such key');
putFile("$dir/evil.cf", "password = \$(touch $T/PWNED)\n");
[, $out] = $sh('v=$(file_kv "$T/evil.cf" password); valid_secret "$v" && echo accepted || echo refused');
ok($out === 'refused' && !is_file("$dir/PWNED"), 'file_kv: a hostile file stays text');
if (@symlink("$dir/a.cf", "$dir/link.cf")) {
    ok($kv('link.cf', 'password')[0] !== 0, 'file_kv: a symbolic link is refused');
} else {
    skip('symlink() is not available', 1);
}
putFile("$dir/t.tpl", "password = \"HASLO_X\"\n@NAME@=HASLO_X HASLO_X\n");
foreach (['plain0123456789abc', 'a&b&c\\1\\&/x/y', "q'q\"q\$HOME\$(id)`id`", 'x/y\\z&&&'] as $val) {
    [, , $out] = $sh('fill "$T/t.tpl" HASLO_X "$V" @NAME@ n', '', ['V' => $val]);
    eq($out, "password = \"$val\"\nn=$val $val\n", "fill puts [$val] in as it stands");
}
foreach (['example.org' => 0, 'mail.example-1.org' => 0, 'xn--d1acufc.xn--p1ai' => 0, 'example' => 1, '-a.org' => 1, "a.org' OR 1=1" => 1, 'a..org' => 1, 'EXAMPLE.org' => 1, str_repeat('a', 47) . '.org' => 1] as $name => $rc) {
    eq($sh('valid_domain "$V"', '', ['V' => $name])[0], $rc, "valid_domain [$name]: " . ($rc === 0 ? 'yes' : 'no'));
}

group('installer/lib.sh: questions');
$ask = static fn(string $answers, string $body, string $set = ''): string => $sh("$set\n$body && echo YES || echo NO", $answers)[1];
foreach (["y\n" => 'YES', "t\n" => 'YES', "Tak\n" => 'YES', "n\n" => 'NO', "\n" => 'NO', '' => 'NO'] as $answer => $want) {
    ok(str_ends_with($ask((string) $answer, 'ask "Go on?"'), $want), 'answer ' . json_encode($answer) . ": $want");
}
ok(str_ends_with($ask("n\n", 'ask "Go on?"', 'YES=1'), 'YES') && str_ends_with($ask("n\n", 'ask "Go on?"', 'DRY=1'), 'YES'), '--yes and --dry-run ask nothing');
ok(str_ends_with($ask("t\n", 'ask_word "New password?" RESET'), 'NO') && str_ends_with($ask("RESET\n", 'ask_word "New password?" RESET'), 'YES'), 'a dangerous step needs the whole word, a "t" is not enough');
ok(str_ends_with($ask("RESET\n", 'ask_word "New password?" RESET', 'YES=1'), 'NO'), '... and --yes never takes it');
[, $out] = $sh('ask_value MAIL_DOMAIN "Domain" valid_domain || echo "none [${MAIL_DOMAIN:-}]"; read -r next; echo "next=$next"', "t\n");
ok($out === "none []\nnext=t", 'a value is asked for on a terminal only, so answers from a pipe never land in it (' . $out . ')');
[, $out] = $sh('ask_value MAIL_DOMAIN "Domain" valid_domain && echo "[$MAIL_DOMAIN]"', '', ['MAIL_DOMAIN' => 'Example.ORG']);
eq($out, '[example.org]', 'a value from the environment is taken, in lower case');
[, $out] = $sh('ask_value MAIL_DOMAIN "Domain" valid_domain || echo "refused [$MAIL_DOMAIN]"', '', ['MAIL_DOMAIN' => "x'; DROP"]);
ok(str_ends_with($out, 'refused []') && str_contains($out, 'cannot be used'), 'a bad value from the environment is refused');

group('installer/lib.sh: a copy before every change, and undo.sh');
putFile("$dir/etc/old.conf", "old\n");
putFile("$dir/etc/live.conf", "one\ntwo\n");
putFile("$dir/etc/sub/gone.conf", "remove me\n");
putFile("$dir/etc/bad.conf", "good\n");
$linked = @link("$dir/etc/live.conf", "$dir/etc/live.hardlink");
foreach (['systemctl', 'visudo', 'doveconf', 'apache2ctl', 'fail2ban-client'] as $tool) {
    putFile("$dir/bin/$tool", "#!/bin/bash\necho \"$tool \$*\" >> \"$T/calls\"\n", 0755);
}
putFile("$dir/new", "new\n");
[$rc, $out] = $sh(<<<'SH'
put "$T/new" "$ETC/old.conf" 644 root root
put "$T/new" "$ETC/fresh.conf" 640 root root
before=${#UNDO[@]}
SAID=0; CHANGED=0
put "$T/new" "$ETC/old.conf" 644 root root
echo "again: said=$SAID changed=$CHANGED undo=$(( ${#UNDO[@]} - before ))"
rewrite "$ETC/live.conf" < <(sed 's/two/TWO/' "$ETC/live.conf")
rewrite "$ETC/live.conf" < /dev/null || echo "empty refused"
remove_file "$ETC/sub/gone.conf"; rmdir "$ETC/sub"
put "$T/new" "$ETC/bad.conf" 644 root root
revert "$ETC/bad.conf"
undo_step systemctl disable --now some.service
for s in apache2 php8.6-fpm dovecot postfix fail2ban; do touched "$s"; done
echo "problems=${#PROBLEMS[@]}"
echo "$BACKUP"
SH);
$copy = $dir . '/backups/' . basename((string) strrchr(trim($out), '/'));
eq([$read('etc/old.conf'), $read('etc/fresh.conf')], ["new\n", "new\n"], 'put: an old file is replaced, a new one is written');
ok(str_contains($out, 'again: said=0 changed=0 undo=0'), 'put a second time: nothing is written and nothing is said');
eq($read('etc/live.conf'), "one\nTWO\n", 'rewrite: the new content');
if ($linked) {
    eq($read('etc/live.hardlink'), "one\nTWO\n", '... in the same file: PHP-FPM holds jail.local by its inode');
} else {
    skip('link() is not available', 1);
}
ok(str_contains($out, 'empty refused') && str_contains($out, 'problems=1'), 'rewrite: empty content is refused and reported');
ok(!is_file("$dir/etc/sub/gone.conf"), 'remove_file');
eq($read('etc/bad.conf'), "good\n", 'revert: the state before this run');
eq([(string) @file_get_contents("$copy/files$T/etc/old.conf"), (string) @file_get_contents("$copy/files$T/etc/sub/gone.conf")], ["old\n", "remove me\n"], 'the copies hold the previous content');
$undo = (string) @file_get_contents("$copy/undo.sh");
ok(strpos($undo, 'systemctl disable --now some.service') < strpos($undo, 'fresh.conf') && strpos($undo, 'systemctl daemon-reload') > strpos($undo, 'old.conf'),
    'undo.sh: units are switched off first, services come after the files');
ok(str_contains($undo, 'systemctl restart dovecot') && !preg_match('/reload\s+dovecot/', $undo), 'undo.sh restarts Dovecot, a reload crashes it when a service disappears');
ok(strpos($undo, 'restart apache2') < strpos($undo, 'restart php8.6-fpm') && str_contains($undo, 'systemctl reload postfix') && str_contains($undo, 'fail2ban-client reload'), 'undo.sh: Apache before PHP-FPM, Postfix and Fail2Ban reload');
[$rc, $out] = $sh('bash "$COPY/undo.sh"', '', ['COPY' => posix($copy)]);
eq([$read('etc/old.conf'), $read('etc/live.conf'), $read('etc/sub/gone.conf'), is_file("$dir/etc/fresh.conf")], ["old\n", "one\ntwo\n", "remove me\n", false], 'undo.sh puts everything back, also into a directory that is gone, and removes what was new');
if ($linked) {
    eq($read('etc/live.hardlink'), "one\ntwo\n", '... jail.local in the same file here too');
} else {
    skip('link() is not available', 1);
}
$calls = $read('calls');
ok(str_contains($calls, 'visudo -c') && strpos($calls, 'doveconf -n') < strpos($calls, 'systemctl restart dovecot'), 'undo.sh checks sudo, and Dovecot before its restart');

group('installer/lib.sh: --dry-run changes nothing');
@unlink("$dir/calls");
putFile("$dir/etc/old.conf", "old\n");
rmTree("$dir/backups");
[$rc, $out] = $sh(<<<'SH'
DRY=1
db() { echo "db $*" >> "$T/calls"; }
put "$T/new" "$ETC/old.conf" 644 root root
put "$T/new" "$ETC/other.conf" 644 root root
rewrite "$ETC/live.conf" < <(echo changed)
remove_file "$ETC/old.conf"
make_dir "$ETC/dir" 755 root root
run touch "$T/etc/ran"
sql "set a new password for x" "ALTER USER x IDENTIFIED BY 'TOP-SECRET'"
sql_file sql/panel_grants.sql
need_user somebody
enable_unit some.timer
echo "changed=$CHANGED backup=[$BACKUP]"
SH);
ok($read('etc/old.conf') === "old\n" && $read('etc/live.conf') === "one\ntwo\n" && !is_file("$dir/etc/other.conf") && !is_dir("$dir/etc/dir") && !is_file("$dir/etc/ran"), 'no file and no directory changes');
ok(!is_dir("$dir/backups") && str_contains($out, 'changed=1 backup=[]'), 'no copies are made, but it is known that something would change');
ok(!str_contains($read('calls'), 'db ') && !str_contains($read('calls'), 'systemctl enable'), 'the database and the services are left alone');
eq(substr_count($out, 'would '), 10, 'each step says what it would do');
ok(!str_contains($out, 'TOP-SECRET'), 'a password is never shown');

group('installer/lib.sh: database accounts');
$account = static function (string $body, string $answers = '') use ($sh, $dir): array {
    @unlink("$dir/sql");
    [, $out] = $sh('db() { cat >> "$T/sql"; }; new_password() { echo 0123456789abcdef0123; }; db_account() { [ -e "$T/known" ]; }' . "\n" . $body, $answers);
    return [$out, is_file("$dir/sql") ? (string) file_get_contents("$dir/sql") : ''];
};
@unlink("$dir/known");
[$out, $sql] = $account('service_account mailx ""; echo "[$ACCOUNT_PASSWORD]"');
ok(str_contains($sql, "CREATE USER 'mailx'@'localhost' IDENTIFIED BY '0123456789abcdef0123'") && str_contains($out, '[0123456789abcdef0123]'), 'a missing account is created with a random password');
touch("$dir/known");
[$out, $sql] = $account('service_account mailx knownpassword012345; echo "[$ACCOUNT_PASSWORD]"');
ok($sql === '' && $out === '[knownpassword012345]', 'an account with a known password is left alone');
[$out, $sql] = $account('service_account mailx "" || echo "left alone"', "n\n");
ok($sql === '' && str_ends_with($out, 'left alone'), 'an account whose password is lost: a question first');
[$out, $sql] = $account('service_account mailx ""', "y\n");
ok(str_starts_with($sql, "ALTER USER 'mailx'@'localhost'"), '... and a new password after a yes');
[, $out] = $sh('db() { echo "ERROR 1045: Access denied"; return 1; }; sql "create x" "CREATE USER x IDENTIFIED BY \'TOP-SECRET\'"; echo "rc=$? problems=${#PROBLEMS[@]}"');
ok(str_contains($out, 'create x: the database refused (ERROR 1045') && str_contains($out, 'rc=1 problems=1') && !str_contains($out, 'TOP-SECRET'), 'a refusal of the database is reported without the password');

group('installer/lib.sh: packages');
$packages = static fn(string $body, string $answers = ''): string
    => $sh('dpkg-query() { [ "${!#}" = here ] && echo installed; }; apt-get() { echo "apt-get $*" >> "$T/calls"; [ ! -e "$T/apt_bad" ]; }' . "\n" . $body . '; echo "rc=$?"', $answers)[1];
@unlink("$dir/calls");
eq($packages('need_packages here'), 'rc=0', 'nothing is missing: no question');
ok(str_contains($packages('need_packages here gone', "n\n"), 'missing packages: apt install --no-install-recommends gone') && $read('calls') === '', 'a "no" leaves the server alone and names the command');
ok(str_contains($packages('need_packages here gone', "y\n"), 'installed: gone') && str_contains($read('calls'), 'install -y -q --no-install-recommends gone'), 'after a yes only the missing one is installed');
touch("$dir/apt_bad");
ok(str_ends_with($packages('need_packages gone', "y\n"), 'rc=1'), 'apt-get fails: the section does not go on');

finish(CHECKS);
