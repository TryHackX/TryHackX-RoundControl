<?php
declare(strict_types=1);

/**
 * With "set -o pipefail" a pipe into a program that may stop reading early fails now and then: the writer gets "Broken pipe".
 * On a busy server mailpanel-check then answered wrongly. Such programs read from <<<"..." instead.
 */

require __DIR__ . '/lib.php';

$early = '/\|\s*(?:grep\s+(?:-\S+\s+)*-[a-zA-Z]*[qm]|head\b|sed\b[^|]*[\d\/;{]\s*q\b|awk\b[^|]*\bexit\b)/';

group('no pipe into a program that stops reading early');
foreach (['a | grep -q x' => 1, 'a | grep -E -qi x' => 1, 'a | tr x y | grep -qxF -- "$z"' => 1, 'a | head -n 1' => 1, 'a | awk \'/x/ { print; exit }\'' => 1, 'a | sed 1q' => 1, "a | sed -n '/x/{p;q}'" => 1, "a | sed -n 's/x/y/p'" => 0,
          'grep -q x <<<"$(a | tr x y)"' => 0, 'a | grep -c .' => 0, 'a | grep -vE x' => 0, 'a || grep -q x file' => 0] as $line => $want) {
    eq(preg_match($early, str_replace('||', ';', $line)), $want, "the search itself: $line");
}
$files = 0;
$mine  = array_filter(glob(ROOT . '/scripts/*') ?: [], static fn(string $f): bool => preg_match('/^set .*pipefail/m', (string) file_get_contents($f)) === 1);
// install.sh sets pipefail for the files it reads; there only an answer that decides something matters
$installer = [ROOT . '/install.sh', ...(glob(ROOT . '/installer/*.sh') ?: []), ...(glob(ROOT . '/tests/server/*.sh') ?: [])];
foreach ([...$mine, ...$installer] as $f) {
    $text  = (string) file_get_contents($f);
    $watch = in_array($f, $installer, true) ? '/\|\s*grep\s+(?:-\S+\s+)*-[a-zA-Z]*[qm]/' : $early;
    $files++;
    $bad = [];
    foreach (explode("\n", $text) as $n => $line) {
        $code = str_replace('||', ';', (string) preg_replace('/^\s*#.*$|"[^"]*(?:tail|head) -n \d+"/', '', $line));
        if (preg_match($watch, $code) === 1) {
            $bad[] = ($n + 1) . ': ' . trim($line);
        }
    }
    eq($bad, [], substr($f, strlen(ROOT) + 1));
}
ok(count($mine) >= 8 && count($installer) >= 10, "$files files looked at");

finish();
