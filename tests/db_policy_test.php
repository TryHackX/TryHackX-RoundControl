<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

$db = ScratchDb::create();
$count = $db->count(...);
$user  = $db->user('mailpolicy');
$plugin = $db->user('roundcubepw');
/** The two files name an account in quotes of their own as well: ... WHERE User = 'mailpolicy' AND Host = 'localhost'. */
$service = static function (string $file) use ($db, $user, $plugin): void {
    $sql = $db->sql($file);
    foreach (['mailpolicy' => $user, 'roundcubepw' => $plugin] as $real => $scratch) {
        $sql = str_replace("User = '$real' AND Host = 'localhost'", "User = '$scratch' AND Host = '$db->host'", $sql);
    }
    $db->run($sql);
};
$service('service_grants.sql');
$db->mailbox('sender@example.test', null, 10, 5);
$db->mailbox('free@example.test', null, 10, 0);
$db->mailbox('global@example.test', null, 10, null);
$db->set(['default_language' => 'pl', 'daily_send_limit' => '4']);

$cf = putFile(tmpDir() . '/policy.cf', 'dsn = "' . $db->dsn() . "\"\nuser = $user\npassword = \"$db->password\"\ntimezone = UTC\nnotify = 0\n");
$noteLog = tmpDir() . '/policy.notes';
$prepended = static fn(string $config, string $more = ''): array => phpCmd('-d', 'auto_prepend_file=' . putFile(tmpDir() . '/prepend_' . md5($config . $more) . '.php',
    '<?php define("CONFIG_FILE", ' . var_export($config, true) . '); function note(string $m): void { file_put_contents(' . var_export($noteLog, true) . ', $m . "\n", FILE_APPEND); } ' . $more),
    ROOT . '/scripts/mailpanel-policy-daily.php');
$cmd   = $prepended($cf);
$notes = static function () use ($noteLog): string {
    $t = (string) @file_get_contents($noteLog);
    @unlink($noteLog);
    return $t;
};

/** The answers of one policy process to requests sent one after another. */
$policy = static function (array ...$requests) use ($cmd): array {
    $in = '';
    foreach ($requests as $rq) {
        foreach ($rq as $k => $v) {
            $in .= "$k=$v\n";
        }
        $in .= "\n";
    }
    preg_match_all('/^action=(.*)$/m', runProc($cmd, $in)[2], $m);
    return $m[1];
};
$rq = static fn(string $user, int $rcpt): array => ['request' => 'smtpd_access_policy', 'sasl_username' => $user, 'recipient_count' => (string) $rcpt];

group('mailpanel-policy-daily.php: limit liczy odbiorców, licznik atomowy');
$act = $policy($rq('sender@example.test', 3), $rq('sender@example.test', 3), $rq('SENDER@example.test', 2), $rq('sender@example.test', 1), $rq('sender@example.test', 10));
ok(str_starts_with($act[0] ?? '', 'DUNNO'), 'limit 5: 3 odbiorców przechodzi');
ok(str_starts_with($act[1] ?? '', 'REJECT'), 'limit 5: kolejne 3 (razem 6) odrzucone');
ok(str_starts_with($act[2] ?? '', 'DUNNO'), 'limit 5: 2 odbiorców (razem 5) przechodzi — adres bez względu na wielkość liter');
ok(str_starts_with($act[3] ?? '', 'REJECT'), 'limit 5: szósty odbiorca odrzucony');
ok(str_starts_with($act[4] ?? '', 'REJECT') && str_contains($act[4], 'Za wiele'), 'wiadomość z 10 odbiorcami przy limicie 5: odrzucona od razu');
eq($count("SELECT cnt FROM send_counters WHERE email = 'sender@example.test' AND day = CURDATE()"), 5, 'licznik w bazie = 5 (odrzucone nie zwiększają)');
$act = $policy($rq('free@example.test', 500), $rq('nobody@elsewhere.test', 3), ['request' => 'smtpd_access_policy', 'sasl_username' => ''], $rq('global@example.test', 4), $rq('global@example.test', 1));
ok(str_starts_with($act[0] ?? '', 'DUNNO'), 'limit 0 = bez limitu');
ok(str_starts_with($act[1] ?? '', 'DUNNO'), 'nieznane konto: DUNNO');
ok(str_starts_with($act[2] ?? '', 'DUNNO'), 'brak sasl_username: DUNNO');
ok(str_starts_with($act[3] ?? '', 'DUNNO') && str_starts_with($act[4] ?? '', 'REJECT'), 'limit globalny 4: cztery przechodzą, piąty odrzucony');
$act = $policy(['request' => 'smtpd_access_policy', 'sasl_username' => 'sender@example.test']);
ok(str_starts_with($act[0] ?? '', 'REJECT'), 'brak recipient_count = 1 odbiorca (limit wyczerpany)');
ok(str_contains($act[0] ?? '', 'Dzienny limit wysylki wyczerpany (5 odbiorcow/dzien)'), 'default_language = pl: odmowa po polsku, tylko ASCII');
$db->set(['default_language' => 'en']);
$act = $policy($rq('sender@example.test', 1), $rq('sender@example.test', 10));
ok(($act[0] ?? '') === 'REJECT Daily sending limit reached (5 recipients/day)', 'język domyślny en — odmowa po angielsku');
ok(str_starts_with($act[1] ?? '', 'REJECT Too many recipients'), '... także odmowa zbyt wielu odbiorców');
$db->exec("DELETE FROM app_settings WHERE k = 'default_language'");
$act = $policy($rq('sender@example.test', 1));
ok(($act[0] ?? '') === 'REJECT Daily sending limit reached (5 recipients/day)', 'bez ustawienia języka — po angielsku (świeża instalacja)');

group('mailpanel-policy-daily.php: równoległe procesy');
$db->exec("DELETE FROM send_counters WHERE email = 'sender@example.test'");
$in = putFile(tmpDir() . '/race.in', str_repeat("request=smtpd_access_policy\nsasl_username=sender@example.test\nrecipient_count=1\n\n", 5));
$procs = [];
for ($i = 0; $i < 4; $i++) {
    $procs[] = proc_open($cmd, [['file', $in, 'r'], ['file', tmpDir() . "/race.$i", 'w'], ['file', tmpDir() . "/race.$i.err", 'w']], $pipes);
}
$dunno = 0;
foreach ($procs as $i => $p) {
    proc_close($p);
    $dunno += substr_count((string) file_get_contents(tmpDir() . "/race.$i"), 'action=DUNNO');
}
eq($dunno, 5, 'cztery równoległe procesy po 5 zapytań: dokładnie 5 przechodzi (limit 5), reszta odrzucona');
eq($count("SELECT cnt FROM send_counters WHERE email = 'sender@example.test' AND day = CURDATE()"), 5, 'licznik po wyścigu = limit');
$notes();

group('mailpanel-policy-daily.php: whatever fails, mail goes out and the journal says so');
$one = "request=smtpd_access_policy\nsasl_username=sender@example.test\nrecipient_count=1\n\n";
$ask = static function (array $cmd, string $in) use ($notes): array {
    $t0 = microtime(true);
    [$rc, , $out, $err] = runProc($cmd, $in);
    return [$rc, $out, $err, $notes(), microtime(true) - $t0];
};
$write = static fn(string $name, string $from, string $to): string => putFile(tmpDir() . "/$name.cf", str_replace($from, $to, (string) file_get_contents($cf)));
[$rc, $out, $err, $log] = $ask($prepended($write('wrong', $db->password, 'wrong-password')), $one);
eq([$rc, $out, $err], [0, "action=DUNNO\n\n", ''], 'a wrong database password: DUNNO and nothing else on both outputs');
ok(str_starts_with($log, 'limit NOT enforced for sender@example.test: ') && !str_contains($log, $db->password), '... the journal: limit NOT enforced, without the password');
[$rc, $out, $err, $log] = $ask($prepended(tmpDir() . '/missing.cf'), $one);
eq([$rc, $out, $err], [0, "action=DUNNO\n\n", ''], 'no settings file: DUNNO');
ok(str_contains($log, 'missing.cf is missing or unreadable: limit NOT enforced'), '... the journal names the file');

$lock = new PDO($db->dsn(), (string) getenv('MP_TEST_DB_USER') ?: 'root', (string) getenv('MP_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$lock->exec('LOCK TABLES virtual_users WRITE');
[, $out, , $log, $sec] = $ask($cmd, $one);
$lock->exec('UNLOCK TABLES');
ok($out === "action=DUNNO\n\n" && $sec < 5 && str_contains($log, 'limit NOT enforced'), sprintf('a locked table: DUNNO after %.1f s instead of waiting for the lock', $sec));

$deaf = putFile(tmpDir() . '/deaf.php', '<?php $s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false);
file_put_contents($argv[1], substr($n, strrpos($n, ":") + 1)); $k = []; $end = time() + 20; while (time() < $end && !is_file($argv[1] . ".stop")) { $c = @stream_socket_accept($s, 1); if ($c) { $k[] = $c; } }');
$portFile = tmpDir() . '/deaf.port';
$p = proc_open(phpCmd($deaf, $portFile), [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', tmpDir() . '/deaf.out', 'w'], ['file', tmpDir() . '/deaf.err', 'w']], $pipes);
for ($i = 0; $i < 100 && (string) @file_get_contents($portFile) === ''; $i++) {
    usleep(50000);
}
$cfDeaf = putFile(tmpDir() . '/deaf.cf', 'dsn = "mysql:host=127.0.0.1;port=' . (int) @file_get_contents($portFile) . ";dbname=x\"\nuser = $user\npassword = \"$db->password\"\n");
[, $out, , $log, $sec] = $ask($prepended($cfDeaf), $one);
touch($portFile . '.stop');
proc_close($p);
ok($out === "action=DUNNO\n\n" && $sec > 2 && $sec < 9 && str_contains($log, 'limit NOT enforced'), sprintf('a database that accepts the connection and stays silent: DUNNO after %.1f s', $sec));

$db->exec("DELETE FROM send_counters");
$p = proc_open($cmd, [['pipe', 'r'], ['pipe', 'w'], ['file', tmpDir() . '/kill.err', 'w']], $pipes);
fwrite($pipes[0], $one);
$first = fgets($pipes[1]) . fgets($pipes[1]);
foreach ($db->column('SELECT ID FROM information_schema.PROCESSLIST WHERE USER = ?', [$user]) as $id) {
    $db->admin->exec("KILL $id");
}
fwrite($pipes[0], "request=smtpd_access_policy\nsasl_username=sender@example.test\nrecipient_count=5\n\n");
fclose($pipes[0]);
$second = (string) stream_get_contents($pipes[1]);
fclose($pipes[1]);
proc_close($p);
eq($first, "action=DUNNO\n\n", 'one recipient of five: DUNNO');
ok(str_starts_with($second, 'action=REJECT '), 'the database dropped the connection in the meantime: a new one, and the limit still counts');
$notes();

group('mailpanel-policy-daily.php: one e-mail a day to a sender who has used up the limit');
$db->exec('DELETE FROM send_counters');
$db->set(['default_language' => 'pl']);
$sent = putFile(tmpDir() . '/sendmail.php', '<?php file_put_contents(' . var_export(tmpDir() . '/sent.txt', true) . ', implode(" ", array_slice($argv, 1)) . "\n" . stream_get_contents(STDIN) . "\n--end--\n", FILE_APPEND); echo "noise"; fwrite(STDERR, "noise");');
$cfMail = $write('mail', 'notify = 0', 'notify = 1');
$mailer = $prepended($cfMail, 'define("SENDMAIL", ' . var_export(phpShell($sent), true) . ');');
[, $out, $err] = $ask($mailer, str_repeat("request=smtpd_access_policy\nsasl_username=sender@example.test\nrecipient_count=4\n\n", 3));
$mails = (string) @file_get_contents(tmpDir() . '/sent.txt');
eq([substr_count($out, 'action=DUNNO'), substr_count($out, 'action=REJECT'), substr_count($mails, '--end--'), $err], [1, 2, 1, ''], 'two refusals, one e-mail; the output of sendmail never reaches Postfix');
ok(str_contains($mails, 'To: <sender@example.test>') && str_contains($mails, 'limit wysyłki: 4 z 5 odbiorców') && str_starts_with($mails, '-oi -f'), 'the e-mail: to the sender, with the numbers, with an empty envelope sender');

group('sql/service_grants.sql and its undo');
$policyPdo = $db->connect('mailpolicy');
$db->denied($policyPdo, 'SELECT password FROM virtual_users', 'mailpolicy: password hashes');
$db->denied($policyPdo, 'SELECT v FROM app_settings', 'mailpolicy: app_settings (CAPTCHA secrets)');
eq($policyPdo->query('SELECT k FROM policy_settings ORDER BY k')->fetchAll(PDO::FETCH_COLUMN), ['daily_send_limit', 'default_language'], 'mailpolicy: two settings through the view');
$pluginPdo = $db->connect('roundcubepw');
$db->denied($pluginPdo, 'SELECT password FROM virtual_users', 'roundcubepw: password hashes');
$db->denied($pluginPdo, "UPDATE virtual_users SET daily_send_limit = 0 WHERE email = 'free@example.test'", 'roundcubepw: another column');
eq($pluginPdo->exec("UPDATE virtual_users SET password = 'new' WHERE email = 'free@example.test'"), 1, 'roundcubepw: password_query of the plugin works');
$service('service_grants_undo.sql');
eq([$db->connect('mailpolicy')->query("SELECT COUNT(*) FROM app_settings WHERE k = 'daily_send_limit'")->fetchColumn() == 1,
    $db->connect('roundcubepw')->query('SELECT COUNT(password) FROM virtual_users')->fetchColumn() > 0], [true, true], 'undo: the rights of 1.4.0 are back');

finish();
