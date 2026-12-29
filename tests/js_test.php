<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$node = null;
foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
    foreach (['node', 'node.exe'] as $name) {
        $node ??= is_file("$dir/$name") ? "$dir/$name" : null;
    }
}
$version = $node === null ? '' : ltrim(runProc([$node, '--version'])[2], "v \r\n");
$scripts = array_merge(glob(ROOT . '/assets/*.js') ?: [], glob(ROOT . '/assets/*/*.js') ?: []);
$tests   = glob(ROOT . '/tests/js/*.test.mjs') ?: [];
if ($version === '' || version_compare($version, '20.19', '<')) {
    skip('no Node.js 20.19 or newer here', 2);
    finish(2);
}

group('JavaScript: syntax of every script');
$bad = [];
foreach ($scripts as $f) {
    $source = (string) file_get_contents($f);
    [$rc, , , $err] = runProc([$node, '--input-type=' . (preg_match('/^(import|export)\b/m', $source) === 1 ? 'module' : 'commonjs'), '--check'], $source);
    if ($rc !== 0) {
        $bad[] = substr($f, strlen(ROOT) + 1) . ': ' . (preg_match('/^SyntaxError: .*$/m', $err, $m) === 1 ? $m[0] : $err);
    }
}
eq($bad, [], 'node --check: ' . count($scripts) . ' files');

group('JavaScript: behaviour (tests/js, run by node --test)');
if ($tests === []) {
    skip('no tests in tests/js', 1);
    finish();
}
[$rc, , $out, $err] = runProc(array_merge([$node, '--test', '--test-reporter=tap'], $tests), '', [], ROOT);
preg_match_all('/^(not )?ok \d+ - (.*?)\s*$(?:\R {2}---\R(.*?)\R {2}\.\.\.)?/ms', $out, $found, PREG_SET_ORDER);
foreach ($found as $t) {
    ok($t[1] === '', str_replace('\\#', '#', $t[2]) . ($t[1] === '' ? '' : ': ' . trim((string) preg_replace('/\s+/', ' ', strstr($t[3] ?? '', 'error:') ?: ''))));
}
ok($rc === 0 && $found !== [], 'node --test ends with 0' . ($rc === 0 ? '' : ": $err"));

finish();
