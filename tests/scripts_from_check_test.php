<?php
declare(strict_types=1);

/**
 * mailpanel-from-check.py: which From headers a signed-in account may send. The rule runs in Python with made-up tables;
 * with python3-milter (Debian, as root or not) the service itself is started and asked over its socket as well.
 */

require __DIR__ . '/lib.php';

const RULES = 91;

$python = null;
foreach (['python3', 'python'] as $p) {
    $found = PHP_OS_FAMILY === 'Windows' ? trim((string) strtok(runProc(['where', $p])[2], "\r\n")) : trim(runProc(['sh', '-c', "command -v $p"])[2]);
    if ($found !== '' && !str_contains($found, 'WindowsApps')
        && runProc([$found, '-I', '-c', 'import inspect, email.utils as u, sys; sys.exit(0 if "strict" in inspect.signature(u.getaddresses).parameters else 9)'])[0] === 0) {
        $python = $found;
        break;
    }
}
if ($python === null) {
    skipSuite('no python with email.utils.getaddresses(strict=True)');
}

$script = ROOT . '/scripts/mailpanel-from-check.py';
$driver = putFile(tmpDir() . '/driver.py', <<<'PY'
import importlib.util, json, sys, time
spec = importlib.util.spec_from_file_location("from_check", sys.argv[1])
m = importlib.util.module_from_spec(spec)
sys.dont_write_bytecode = True
spec.loader.exec_module(m)
data = json.load(sys.stdin)

class Tables(m.Maps):
    def lookup(self, table, key):
        if data["broken"]:
            raise m.MapError(table)
        return data["tables"][table].get(key)

names = {m.NOT_ONE: "one", m.NOT_YOURS: "yours", m.NAME: "name", m.SENDER: "sender", None: "ok"}
out = []
for c in data["cases"]:
    t = time.monotonic()
    try:
        r = names[m.verdict(c["login"], c["from"], c["resent"], Tables("/etc/postfix", "senders", ["mysql:domains", "Plain.example"]), c["sender"])]
    except m.MapError:
        r = "map error"
    out.append([r, round(time.monotonic() - t, 2)])
print(json.dumps(out))
PY);
$tables = [
    'senders' => ['jan@example.org' => 'jan@example.org', 'ala@example.org' => 'ala@example.org', 'admin@example.org' => 'admin@example.org',
                  'sklep@example.org' => 'jan@example.org', 'postmaster@example.org' => 'admin@example.org', 'biuro@example.org' => 'Jan@example.org,ala@example.org',
                  'lista@example.org' => 'ala@example.org, jan@example.org',
                  '@cala.example' => 'jan@example.org', 'ala@cala.example' => 'ala@example.org'],
    'mysql:domains' => ['example.org' => '1', 'druga.example' => '1', 'cala.example' => '1'],
];
$ask = static function (array $cases, bool $broken = false) use ($python, $driver, $script, $tables): array {
    $in = ['tables' => $tables, 'broken' => $broken, 'cases' => array_map(static fn(array $c): array => ['login' => $c[2] ?? 'jan@example.org', 'from' => (array) $c[0], 'resent' => (array) ($c[3] ?? []), 'sender' => (array) ($c[4] ?? [])], $cases)];
    [$rc, $all, $out] = runProc([$python, '-I', '-X', 'utf8', '-B', $driver, $script], json_encode($in, JSON_THROW_ON_ERROR));
    $r = json_decode($out, true);
    if ($rc !== 0 || !is_array($r)) {
        throw new RuntimeException("the driver failed: $all");
    }
    return $r;
};
$b64 = static fn(string $s): string => '=?utf-8?B?' . base64_encode($s) . '?=';

$cases = [
    'own address'                                      => ['Jan <jan@example.org>', 'ok'],
    '... without a name'                               => ['jan@example.org', 'ok'],
    '... in capitals'                                  => ['JAN@Example.ORG', 'ok'],
    '... with +something'                              => ['<jan+shop@example.org>', 'ok'],
    'an alias of the account'                          => ['Shop <sklep@example.org>', 'ok'],
    '... with +something'                              . ' (alias)' => ['sklep+a@example.org', 'ok'],
    'an alias of several accounts'                     => ['biuro@example.org', 'ok'],
    '... the other account'                            => ['biuro@example.org', 'ok', 'ala@example.org'],
    '... a list with spaces'                           => ['lista@example.org', 'ok'],
    '... an account outside the list'                  => ['biuro@example.org', 'yours', 'admin@example.org'],
    'the signed-in name in capitals'                   => ['jan@example.org', 'ok', 'JAN@example.org'],
    'somebody else'                                    => ['Administrator <admin@example.org>', 'yours'],
    'an alias of somebody else'                        => ['postmaster@example.org', 'yours'],
    'an address outside the server'                    => ['jan@gmail.example', 'yours'],
    'an address that does not exist'                   => ['nobody@example.org', 'yours'],
    'a name that only starts the same'                 => ['jan2@example.org', 'yours'],
    'no From at all'                                   => [[], 'one'],
    'two From headers'                                 => [['jan@example.org', 'admin@example.org'], 'one'],
    '... the same address twice'                       => [['jan@example.org', 'jan@example.org'], 'one'],
    'two addresses'                                    => ['jan@example.org, admin@example.org', 'one'],
    'two addresses in brackets'                        => ['<admin@example.org> <jan@example.org>', 'one'],
    'an empty header'                                  => ['', 'one'],
    'empty brackets'                                   => ['<>', 'one'],
    'a name without an address'                        => ['Jan', 'one'],
    'an address without a domain'                      => ['<jan>', 'one'],
    'a group'                                          => ['"admin@example.org": jan@example.org;', 'one'],
    'a route'                                          => ['<@admin.example.org:jan@example.org>', 'one'],
    'a control character'                              => ["Jan\x01 <jan@example.org>", 'one'],
    'a stray carriage return'                          => ["jan@example.org\rFrom: admin@example.org", 'one'],
    'broken base64 in the name'                        => ['=?utf-8?B?a?= <jan@example.org>', 'one'],
    'an unknown character set'                         => ['=?x-none?Q?Jan?= <jan@example.org>', 'one'],
    'a folded header'                                  => ["Jan\n  Kowalski\r\n\t<jan@example.org>", 'ok'],
    'Polish letters'                                   => ['Łukasz Żółć <jan@example.org>', 'ok'],
    'Polish letters, encoded'                          => [$b64('Łukasz Żółć') . ' <jan@example.org>', 'ok'],
    'Polish letters in ISO-8859-2'                     => ['=?iso-8859-2?Q?=A3ukasz_=AF=F3=B3=E6?= <jan@example.org>', 'ok'],
    'a comma and brackets in a quoted name'            => ['"Kowalski, Jan (office)" <jan@example.org>', 'ok'],
    'the own address as the name, unquoted'            => ['jan@example.org <jan@example.org>', 'ok'],
    'an alias of the account as the name'              => ['"sklep@example.org" <jan@example.org>', 'ok'],
    'a foreign address as the name'                    => ['"jan@gmail.example" <jan@example.org>', 'ok'],
    'a name with the domain only'                      => ['Jan z example.org <jan@example.org>', 'ok'],
    'Jan @ example.org is a text, not an address'      => ['"Jan @ example.org" <jan@example.org>', 'ok'],
    'another address of ours as the name'              => ['"admin@example.org" <jan@example.org>', 'name'],
    '... unquoted'                                     => ['admin@example.org <jan@example.org>', 'name'],
    '... in another domain of ours'                    => ['"szef@DRUGA.example" <jan@example.org>', 'name'],
    '... in a domain written in main.cf'               => ['"szef@plain.example" <jan@example.org>', 'name'],
    '... among other words'                            => ['"Support (admin@example.org)" <jan@example.org>', 'name'],
    '... in a comment'                                 => ['jan@example.org (admin@example.org)', 'name'],
    '... encoded'                                      => [$b64('Admin <admin@example.org>') . ' <jan@example.org>', 'name'],
    '... encoded inside quotes'                        => ['"=?utf-8?Q?admin=40example.org?=" <jan@example.org>', 'name'],
    '... cut into two encoded words'                   => ['=?utf-8?Q?admin=40exam?= =?utf-8?Q?ple.org?= <jan@example.org>', 'name'],
    '... with a full-width @'                          => ['"admin＠example.org" <jan@example.org>', 'name'],
    '... with an invisible character'                  => ["\"admin@exam\u{200B}ple.org\" <jan@example.org>", 'name'],
    '... with a backslash'                             => ['"admin@example\.org" <jan@example.org>', 'name'],
    '... with quotes in the middle'                    => ['"admin"@example.org <jan@example.org>', 'one'],
    '... with a space before @'                        => ['"admin @example.org" <jan@example.org>', 'name'],
    '... with a full stop after it'                    => ['"admin@example.org." <jan@example.org>', 'name'],
    '... with a letter of another alphabet'            => ["\"\u{0430}dmin@example.org\" <jan@example.org>", 'name'],
    '... in a subdomain of ours'                       => ['"admin@mail.example.org" <jan@example.org>', 'name'],
    '... behind an address without a domain'           => ['"x@. y@- admin@example.org" <jan@example.org>', 'name'],
    '... behind half a character'                      => ['=?utf-7?Q?+2AA-@example.org?= admin@example.org <jan@example.org>', 'name'],
    '... behind a zero byte'                           => ['=?utf-16?B?AAA=?=@example.org admin@example.org <jan@example.org>', 'name'],
    'a domain that only ends the same'                 => ['"jan@myexample.org" <jan@example.org>', 'ok'],
    'brackets inside brackets, 600 deep'               => [str_repeat('(', 600) . 'a' . str_repeat(')', 600) . ' admin@example.org', 'one'],
    '... in front of the own address'                  => [str_repeat('(', 600) . 'a' . str_repeat(')', 600) . ' jan@example.org', 'one'],
    '... with a letter of another alphabet in the domain' => ["\"admin@ex\u{0430}mple.org\" <jan@example.org>", 'name'],
    '... in capitals of another alphabet'              => ["\"admin@ex\u{0410}mple.org\" <jan@example.org>", 'name'],
    '... with an invisible joiner'                     => ["\"admin@exam\u{034F}ple.org\" <jan@example.org>", 'name'],
    '... with a variation selector'                    => ["\"admin@example\u{FE0F}.org\" <jan@example.org>", 'name'],
    '... with a blank letter'                          => ["\"admin@exam\u{3164}ple.org\" <jan@example.org>", 'name'],
    '... written backwards and turned round'           => ["\"\u{202E}gro.elpmaxe@nimda\" <jan@example.org>", 'one'],
    'a name in Arabic with a direction mark'           => ["\"\u{200F}\u{0645}\u{0631}\u{062D}\u{0628}\u{0627}\" <jan@example.org>", 'ok'],
    'a foreign address in Cyrillic as the name'        => ["\"\u{043F}\u{043E}\u{0447}\u{0442}\u{0430}@\u{043F}\u{0440}\u{0438}\u{043C}\u{0435}\u{0440}.\u{0440}\u{0444}\" <jan@example.org>", 'ok'],
    'the owner of the whole domain, a free address'    => ['nowhere@cala.example', 'ok'],
    '... an address that has its own owner'            => ['ala@cala.example', 'yours'],
    'the whole domain belongs to somebody else'        => ['nowhere@cala.example', 'yours', 'ala@example.org'],
    'resent: a foreign author'                         => ['Ktos <ktos@gmail.example>', 'ok', 'jan@example.org', 'jan@example.org'],
    'resent: an author of ours'                        => ['admin@example.org', 'yours', 'jan@example.org', 'jan@example.org'],
    '... in a subdomain'                               => ['Files <admin@files.example.org>', 'yours', 'jan@example.org', 'jan@example.org'],
    '... with a full stop at the end'                  => ['admin@example.org.', 'yours', 'jan@example.org', 'jan@example.org'],
    '... with full-width letters'                      => ['admin@ｅｘａｍｐｌｅ。org', 'yours', 'jan@example.org', 'jan@example.org'],
    '... with an invisible character in the domain'    => ["admin@exam\u{200B}ple.org", 'yours', 'jan@example.org', 'jan@example.org'],
    'resent: a foreign domain with other letters'      => ['ktos@żółw.example', 'ok', 'jan@example.org', 'jan@example.org'],
    'resent by somebody else'                          => ['ktos@gmail.example', 'yours', 'jan@example.org', 'ala@example.org'],
    'resent: a foreign author who shows ours'          => ['"admin@example.org" <x@evil.example>', 'name', 'jan@example.org', 'jan@example.org'],
    'resent twice, the account on top'                 => ['ktos@gmail.example', 'ok', 'jan@example.org', ['jan@example.org', 'inny@gmail.example']],
    'resent twice, the account below'                  => ['ktos@gmail.example', 'yours', 'jan@example.org', ['inny@gmail.example', 'jan@example.org']],
    'Sender: the own address'                          => ['jan@example.org', 'ok', 'jan@example.org', [], 'Jan <jan@example.org>'],
    '... an alias of the account'                      => ['jan@example.org', 'ok', 'jan@example.org', [], 'sklep@example.org'],
    '... an address outside the server'                => ['jan@example.org', 'ok', 'jan@example.org', [], 'jan@gmail.example'],
    '... another address of ours'                      => ['jan@example.org', 'sender', 'jan@example.org', [], 'Admin <admin@example.org>'],
    '... another address of ours in the second one'    => ['jan@example.org', 'sender', 'jan@example.org', [], ['jan@example.org', 'admin@example.org']],
];
group('the rule: one From header, one address, the own one or an alias; no other address of ours in sight');
$start = seen();
$got = $ask(array_values($cases));
foreach (array_keys($cases) as $i => $label) {
    eq($got[$i][0], $cases[$label][1], $label . ': ' . show($cases[$label][0]));
}
blockSize($start, RULES, 'the rule');

group('long headers are answered quickly');
$long = [
    'a name of 9 KB'                       => [str_repeat('x', 9000) . ' <jan@example.org>', 'one'],
    '90000 open brackets'                  => [str_repeat('(', 90000) . ' <jan@example.org>', 'one'],
    '4000 characters that never close'     => ['"' . str_repeat('\\"', 1990) . ' <jan@example.org>', 'one'],
    '150 foreign addresses in the name'    => [implode(' ', array_map(static fn(int $i): string => "a$i@b$i.example", range(1, 150))) . ' <jan@example.org>', 'name'],
    '4000 characters without a space'      => [str_repeat('a', 4000) . ' <jan@example.org>', 'ok'],
];
$got = $ask(array_values($long));
foreach (array_keys($long) as $i => $label) {
    ok($got[$i][0] === $long[$label][1] && $got[$i][1] < 1, "$label: {$got[$i][0]} after {$got[$i][1]} s");
}

group('a table that does not answer is an error, never a refusal');
$got = $ask([['admin@example.org'], ['"admin@example.org" <jan@example.org>'], ['jan@example.org']], true);
eq(array_column($got, 0), ['map error', 'map error', 'ok'], 'the service lets such mail through and writes it down; the own address needs no table');
$text = repoFile('scripts/mailpanel-from-check.py');
ok(preg_match('/except \(MapError, OSError, MemoryError\) as e:\s+log\(4, [^\n]*?NOT CHECKED[^\n]*\n\s+return Milter\.ACCEPT\s+except Exception as e:\s+log\(4, [^\n]*\n\s+reason = NOT_ONE\n/', $text) === 1,
    'the service: only a table that does not answer means "let through"; a header that breaks the check is refused');
ok(preg_match('/CONTINUE if self\.login else Milter\.ACCEPT/', $text) === 1, 'the service: mail without a sign-in is not its business');

group('postmap -q: found, not there, broken');
if (PHP_OS_FAMILY === 'Windows') {
    skip('needs an executable script', 6);
} else {
    $dir = tmpDir('postmap');
    putFile("$dir/postmap", "#!/bin/sh\necho \"\$*\" >> $dir/calls\ncase \"\$4\" in\n  found@x) echo 'jan@x,ala@x' ;;\n  none@x) echo 'postmap: warning: main.cf, line 5: overriding earlier entry' >&2; exit 1 ;;\n"
        . "  down@x) echo 'postmap: fatal: table mysql:x: query error' >&2; exit 1 ;;\n  slow@x) sleep 5 ;;\n  *) exit 3 ;;\nesac\n", 0755);
    $py = putFile("$dir/maps.py", <<<'PY'
import importlib.util, json, sys
spec = importlib.util.spec_from_file_location("from_check", sys.argv[1])
m = importlib.util.module_from_spec(spec)
spec.loader.exec_module(m)
m.POSTMAP, m.LOOKUP_SECONDS = sys.argv[2], 1
t = m.Maps("/etc/postfix", "mysql:/etc/x.cf", ["proxy:mysql:/etc/d.cf", "plain.example"])
out = []
for key in ("found@x", "none@x", "down@x", "slow@x", "odd@x", "found@x", "none@x"):
    try:
        out.append(t.lookup("mysql:/etc/x.cf", key))
    except m.MapError as e:
        out.append("error")
print(json.dumps([out, t.domain_maps, sorted(t.domain_names)]))
PY);
    [, , $out] = runProc([$python, '-I', '-B', $py, $script, "$dir/postmap"]);
    [$r, $maps, $names] = json_decode($out, true) ?: [[], [], []];
    eq(array_slice($r, 0, 2), ['jan@x,ala@x', null], 'an answer and "not there", also with an unrelated warning');
    eq(array_slice($r, 2, 3), ['error', 'error', 'error'], 'a fatal error, no answer in time and an odd exit code are errors');
    eq(array_slice($r, 5), ['jan@x,ala@x', null], 'asked again: the same answers');
    $calls = file("$dir/calls", FILE_IGNORE_NEW_LINES) ?: [];
    eq(count(array_keys($calls, '-c /etc/postfix -q found@x mysql:/etc/x.cf', true)), 1, '... from memory');
    eq([$maps, $names], [['mysql:/etc/d.cf'], ['plain.example']], 'domains: tables without proxy:, plain names as they are');
    ok(runProc([$python, '-I', '-B', $script, '--probe', '--port', '1'])[0] === 2, '--probe without a service: code 2');
}

group('the service itself');
if (PHP_OS_FAMILY === 'Windows' || runProc([$python, '-I', '-c', 'import Milter'])[0] !== 0) {
    skip('no python3-milter on this machine', 8);
} else {
    $dir  = tmpDir('service');
    $port = random_int(20000, 40000);
    putFile("$dir/postmap", "#!/bin/sh\n[ -e $dir/down ] && { echo 'postmap: fatal: x' >&2; exit 1; }\ncase \"\$4 \$5\" in\n  'example.org mysql:d') echo 1 ;;\n  'sklep@example.org mysql:s') echo jan@example.org ;;\n  *) exit 1 ;;\nesac\n", 0755);
    $copy = putFile("$dir/from-check.py", str_replace('POSTMAP = "/usr/sbin/postmap"', 'POSTMAP = "' . $dir . '/postmap"', $text, $n));
    eq($n, 1, 'the path of postmap is in one place');
    $p = proc_open([$python, '-I', '-B', $copy, '--port', (string) $port, '--sender-map', 'mysql:s', '--domains', 'mysql:d'], [['file', '/dev/null', 'r'], ['file', "$dir/out", 'w'], ['file', "$dir/err", 'w']], $pipes);
    $probe = static fn(string $login, string $from): array => runProc([$python, '-I', '-B', $copy, '--probe', '--port', (string) $port, '--login', $login, '--sender', $from]);
    for ($i = 0; $i < 100 && $probe('a@example.org', 'a@example.org')[0] === 2; $i++) {
        usleep(100000);
    }
    [$rc, $out] = $probe('jan@example.org', 'admin@example.org');
    eq([$rc, $out], [0, '550 5.7.1 The From address does not belong to the signed-in account'], 'somebody else: 550 5.7.1 and one sentence');
    eq($probe('jan@example.org', '"admin@example.org" <jan@example.org>')[1], '550 5.7.1 The name in the From field shows an address of somebody else', 'another address in the name: 550 5.7.1');
    $broken = [str_repeat('(', 600) . 'a' . str_repeat(')', 600) . ' admin@example.org', '=?utf-7?Q?+2AA-@example.org?= admin@example.org <jan@example.org>', '=?utf-16?B?AAA=?=@example.org admin@example.org <jan@example.org>'];
    eq(array_map(static fn(string $from): int => $probe('jan@example.org', $from)[0], $broken), [0, 0, 0], 'headers made to break the check: refused');
    eq([$probe('jan@example.org', 'jan@example.org')[0], $probe('jan@example.org', 'Sklep <sklep@example.org>')[0], $probe('', 'admin@example.org')[0]], [1, 1, 1], 'own address, an alias, no sign-in: let through');
    touch("$dir/down");
    [$rc, ] = $probe('jan@example.org', 'postmaster@example.org');
    $log = (string) file_get_contents("$dir/err");
    ok($rc === 1 && str_contains($log, '<4>') && str_contains($log, 'NOT CHECKED, the mail of jan@example.org was let through'), 'the tables are down: let through, with a line in the journal');
    ok(str_contains($log, "rejected: login=jan@example.org from='admin@example.org'"), 'a refusal is in the journal with the account and the header');
    proc_terminate($p, 15);
    for ($i = 0; $i < 100 && proc_get_status($p)['running']; $i++) {
        usleep(100000);
    }
    ok(!proc_get_status($p)['running'], 'SIGTERM ends it');
}

group('the unit and the Postfix settings');
$unit = repoFile('system/systemd/mailpanel-from-check.service');
foreach (['User=mailfrom', 'SupplementaryGroups=postfix', 'Restart=always', 'NoNewPrivileges=true', 'ProtectSystem=strict', 'IPAddressDeny=any', 'IPAddressAllow=localhost'] as $l) {
    ok(preg_match('/^' . preg_quote($l, '/') . '$/m', $unit) === 1, $l);
}
$cf = repoFile('system/postfix/master.cf.snippet');
ok(preg_match('/mua_milters = \{ inet:127\.0\.0\.1:8892, connect_timeout=5s, command_timeout=10s, content_timeout=30s, default_action=accept \}, inet:localhost:8891/', $cf) === 1, 'Postfix: short time limits, a service that is away lets mail through, OpenDKIM last');
ok(str_contains($cf, 'inet:127.0.0.1:8892') && str_contains($text, 'PORT = 8892'), 'the same port in both places');

finish();
