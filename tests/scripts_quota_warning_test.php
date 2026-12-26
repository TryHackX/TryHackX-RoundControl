<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const CHECKS = 19;

$bash = needBash(CHECKS);
$dir  = tmpDir('quota');
putFile("$dir/lda", "#!/bin/bash\n{ echo \"\$*\"; cat; } > '" . posix("$dir/mail") . "'\nexit \$(cat '" . posix("$dir/rc") . "')\n", 0755);
putFile("$dir/doveadm", "#!/bin/bash\n[ \"\$*\" = '-f tab quota get -u jan.k+x@example.org' ] || { echo 'User does not exist' >&2; exit 67; }\ncat '" . posix("$dir/quota") . "'\n", 0755);
$script = putFile("$dir/warn.sh", shellScript('scripts/mailpanel-quota-warning.sh', ['LDA' => posix("$dir/lda"), 'DOVEADM' => posix("$dir/doveadm")]));
$warn = static function (array $args, string $quota = '', int $ldaCode = 0) use ($bash, $script, $dir): array {
    @unlink("$dir/mail");
    file_put_contents("$dir/quota", $quota);
    file_put_contents("$dir/rc", (string) $ldaCode);
    [$rc, ] = runProc([$bash, posix($script), ...$args]);
    return [$rc, (string) @file_get_contents("$dir/mail")];
};
$user = 'jan.k+x@example.org';

group('mailpanel-quota-warning.sh: one e-mail into the mailbox itself');
[$rc, $mail] = $warn(['80', $user], "Quota name\tType\tValue\tLimit\t%\nUser quota\tSTORAGE\t860160\t1048576\t82\nUser quota\tMESSAGE\t12\t-\t0\n");
eq($rc, 0, 'code 0');
[$args, $text] = explode("\n", $mail, 2) + [1 => ''];
eq($args, "-d $user -o quota_enforce=no", 'dovecot-lda delivers past the limit');
[$head, $body] = explode("\n\n", $text, 2) + [1 => ''];
$h = iconv_mime_decode_headers($head, 0, 'UTF-8');
eq([$h['To'] ?? '', $h['From'] ?? '', $h['Auto-Submitted'] ?? ''], ["<$user>", '"Serwer poczty / Mail server" <postmaster@example.org>', 'auto-generated'], 'from the postmaster of the domain; marked as automatic, so no absence reply answers it');
eq($h['Subject'] ?? '', 'Skrzynka jest zajęta w ponad 80% / Your mailbox is more than 80% full', 'the subject in both languages');
ok(!preg_match('/^.{999,}$/m', $text) && !preg_match('/^(?=.*[^\x00-\x7F])/m', $head), 'headers in ASCII, no line too long for mail');
ok(str_contains($body, 'jest zajęta w ponad 80%.') && str_contains($body, 'Zajęte: 840 MB z 1024 MB, zostało: 184 MB.'), 'Polish: how much is used and left');
ok(str_contains($body, 'is more than 80% full.') && str_contains($body, 'Used: 840 MB of 1024 MB, left: 184 MB.'), 'English: the same numbers');
[, $mail] = $warn(['95', $user], "Quota name\tType\tValue\tLimit\t%\nUser quota\tSTORAGE\t3002\t2048\t146\n");
ok(str_contains($mail, 'Zajęte: 2.9 MB z 2.0 MB, zostało: 0.0 MB.'), 'a mailbox over its limit: nothing left, never a negative number');
foreach (['Dovecot gives no numbers' => '', 'no limit' => "Quota name\tType\tValue\tLimit\t%\nUser quota\tSTORAGE\t3002\t-\t0\n"] as $label => $quota) {
    [$rc, $mail] = $warn(['95', $user], $quota);
    ok($rc === 0 && str_contains($mail, 'ponad 95%') && !str_contains($mail, 'Zajęte:') && !str_contains($mail, 'Used:'), "$label: the e-mail goes without them");
}
[$rc, ] = $warn(['95', $user], '', 75);
eq($rc, 75, 'the code of dovecot-lda is passed on');

group('mailpanel-quota-warning.sh: arguments');
foreach ([[], ['95'], ['x', $user], ['9999', $user], ['95', $user, 'x'], ['95', '../x'], ['95', '-d@example.org'], ['95', "jan@example.org\nBcc: x@y.pl"]] as $bad) {
    [$rc, $mail] = $warn($bad);
    ok($rc === 1 && $mail === '', 'refused, code 1: [' . implode(' ', $bad) . ']');
}

finish(CHECKS);
