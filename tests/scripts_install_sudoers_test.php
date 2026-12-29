<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const CHECKS = 15;

$bash = needBash(CHECKS);
$s    = tmpDir('sudo');
$T    = posix($s);
mkdir("$s/sudoers.d");
mkdir("$s/root");

group('installer/helpers.sh: install_sudoers_file never leaves a broken sudo behind');
// visudo -cf FILE refuses a file with the word BROKEN; visudo -c (the whole configuration) also one with CONFLICT
putFile("$s/fn.sh", <<<'SH'
set -uo pipefail
. "$R/installer/lib.sh"; . "$R/installer/helpers.sh"
BACKUP_ROOT="$T/root/copies"; RUN_USER=mailweb
install() { while [ $# -gt 2 ]; do shift; done; cp -- "$1" "$2"; }
visudo() { if [ "$1" = "-cf" ]; then ! grep -q BROKEN "$2"; else ! grep -qsE "BROKEN|CONFLICT" "$T"/sudoers.d/mailpanel "$T"/sudoers.d/other; fi; }

SH);

/** Exit code, output, and the rules in force afterwards (null = no file). */
$install = static function (string $new, ?string $old, string $other = '') use ($bash, $s, $T): array {
    foreach (['mailpanel' => $old, 'other' => $other] as $f => $text) {
        $text === null ? @unlink("$s/sudoers.d/$f") : putFile("$s/sudoers.d/$f", $text);
    }
    putFile("$s/new", $new);
    [$rc, $out] = runProc([$bash, '-c', '. "$T/fn.sh"; install_sudoers_file "$T/new" "$T/sudoers.d/mailpanel"'], '', ['T' => $T, 'R' => posix(ROOT)]);
    return [$rc, $out, is_file("$s/sudoers.d/mailpanel") ? file_get_contents("$s/sudoers.d/mailpanel") : null];
};
$leftovers = static fn(): array => array_values(array_diff(scandir("$s/sudoers.d") ?: [], ['.', '..', 'mailpanel', 'other']));

[$rc, , $now] = $install("new rules\n", "old rules\n");
ok($rc === 0 && $now === "new rules\n", 'a good file replaces the previous one');
eq($leftovers(), [], '... and leaves no staged file behind');
eq(array_map('file_get_contents', glob("$s/root/copies/*/files$T/sudoers.d/mailpanel") ?: []), ["old rules\n"], '... and the old one lies among the copies for undo.sh');
[$rc, , $now] = $install("new rules\n", null);
ok($rc === 0 && $now === "new rules\n", 'a good file on a server that had none');

[$rc, $out, $now] = $install("CONFLICT with another file\n", "old rules\n");
ok($rc === 1 && $now === "old rules\n", 'the whole configuration fails with the new file: the previous rules are back, exit 1');
ok(str_contains($out, 'the previous state is back') && !str_contains($out, 'STILL reports an error'), '... and the message says so');
eq($leftovers(), [], '... no leftovers');
[$rc, , $now] = $install("CONFLICT with another file\n", null);
ok($rc === 1 && $now === null, 'the same without a previous file: the new one is removed');

[$rc, , $now] = $install("BROKEN\n", "old rules\n");
ok($rc === 1 && $now === "old rules\n", 'visudo refuses the file itself: nothing is replaced');
eq($leftovers(), [], '... no staged file');
[$rc, $out, $now] = $install("new rules\n", "old rules\n", "BROKEN\n");
ok($rc === 1 && $now === "old rules\n" && str_contains($out, 'before any change'), 'sudo broken before the start: hands off');

group('system/sudoers.d/mailpanel: the real visudo');
$visudo = PHP_OS_FAMILY === 'Windows' ? '' : '/usr/sbin/visudo';
if ($visudo !== '' && is_file($visudo)) {
    [$rc, $out] = runProc([$visudo, '-cf', putFile("$s/mailpanel", repoFile('system/sudoers.d/mailpanel'), 0440)]);
    ok($rc === 0, "visudo -cf accepts the rules ($out)");
    putFile("$s/bad", repoFile('system/sudoers.d/mailpanel') . "ROUNDCONTROL_USER ALL=(root) NOPASSWD /bin/true\n", 0440);
    [$rc, ] = runProc([$visudo, '-cf', "$s/bad"]);
    ok($rc !== 0, 'visudo -cf refuses a rule without its colon (the check is real)');
} else {
    skip('no visudo here', 2);
}
$users = [];
foreach (explode("\n", (string) preg_replace('/\\\\\n\s*/', ' ', repoFile('system/sudoers.d/mailpanel'))) as $line) {
    if (preg_match('/^(\S+)\s+\S+\s*=\s*\(/', $line, $u) === 1) {
        $users[$u[1]] = true;
    }
}
eq(array_keys($users), ['ROUNDCONTROL_USER'], 'every rule names the panel\'s own user alias');
ok(preg_match_all('/^User_Alias ROUNDCONTROL_USER = mailweb$/m', repoFile('system/sudoers.d/mailpanel')) === 1, 'the alias is set in one line, the one install.sh rewrites');

finish(CHECKS);
