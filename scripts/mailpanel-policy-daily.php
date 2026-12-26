#!/usr/bin/php
<?php
declare(strict_types=1);

// Postfix policy service (spawn, user nobody): the daily sending limit of each mailbox, counted in recipients.
// Settings: /etc/mailpanel-policy.cf. Log: journalctl -t mailpanel-policy. By hand:
//   printf 'request=smtpd_access_policy\nsasl_username=user@example.org\n\n' | sudo -u nobody php /usr/local/bin/mailpanel-policy-daily.php
// With --selftest it only tries the database, changes nothing and ends with 0 (works) or 1 (the reason stands on the screen).
// Nothing but the answer may reach standard output or standard error: Postfix reads both as one reply.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', 'syslog');
ini_set('pcre.jit', '0');
openlog('mailpanel-policy', LOG_PID, LOG_MAIL);

defined('CONFIG_FILE') || define('CONFIG_FILE', '/etc/mailpanel-policy.cf');
defined('SENDMAIL') || define('SENDMAIL', '/usr/bin/timeout 10 /usr/sbin/sendmail');

if (!function_exists('note')) {
    function note(string $message): void
    {
        syslog(LOG_WARNING, $message);
    }
}

/** @param array<string,mixed> $cfg */
function connect(array $cfg): PDO
{
    ini_set('mysqlnd.net_read_timeout', '5');
    $db = new PDO(
        (string) ($cfg['dsn'] ?? ''),
        (string) ($cfg['user'] ?? ''),
        (string) ($cfg['password'] ?? ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
    );
    $db->exec('SET SESSION lock_wait_timeout = 2, innodb_lock_wait_timeout = 2, max_statement_time = 3');
    return $db;
}

/** @return array<string,string> */
function texts(string $lang): array
{
    if ($lang === 'pl') {
        return [
            'reject_daily' => 'Dzienny limit wysylki wyczerpany (:limit odbiorcow/dzien)',
            'reject_big'   => 'Za wiele odbiorcow w jednej wiadomosci wzgledem dziennego limitu (:limit odbiorcow/dzien)',
            'from_name'    => 'Serwer pocztowy',
            'subject'      => 'Wiadomość nie została wysłana — dzienny limit wyczerpany',
            'body'         => "Twoja ostatnia wiadomość NIE została wysłana.\n\n"
                . "Wykorzystano dzienny limit wysyłki: :sent z :limit odbiorców (każdy adresat wiadomości liczy się osobno).\n"
                . "Licznik wyzeruje się o północy — wtedy wysyłka znów będzie możliwa.\n"
                . "Kolejne próby wysyłki dzisiaj również zostaną odrzucone (ta informacja\n"
                . "wysyłana jest tylko raz dziennie).\n\n"
                . "Jeśli potrzebujesz wyższego limitu, skontaktuj się z administratorem.\n\n"
                . "-- \nSerwer pocztowy :domain (wiadomość automatyczna, nie odpowiadaj)",
        ];
    }
    return [
        'reject_daily' => 'Daily sending limit reached (:limit recipients/day)',
        'reject_big'   => 'Too many recipients in one message for the daily limit (:limit recipients/day)',
        'from_name'    => 'Mail server',
        'subject'      => 'Your message was not sent — daily limit reached',
        'body'         => "Your last message was NOT sent.\n\n"
            . "The daily sending limit has been used up: :sent of :limit recipients (every recipient of a message counts separately).\n"
            . "The counter resets at midnight — you will be able to send again then.\n"
            . "Further attempts to send today will also be rejected (this notice\n"
            . "is sent only once a day).\n\n"
            . "If you need a higher limit, contact the administrator.\n\n"
            . "-- \nMail server :domain (automatic message, do not reply)",
    ];
}

function setting(PDO $db, string $key): ?string
{
    $st = $db->prepare('SELECT v FROM policy_settings WHERE k = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string) $v;
}

function language(PDO $db): string
{
    return setting($db, 'default_language') === 'pl' ? 'pl' : 'en';
}

/**
 * @param array<string,mixed> $cfg
 * @return array{0:string,1:?array{limit:int,sent:int,lang:string}} the answer and the notice due to the sender
 */
function decide(PDO $db, array $cfg, string $user, int $recipients): array
{
    $st = $db->prepare('SELECT daily_send_limit FROM virtual_users WHERE email = ?');
    $st->execute([$user]);
    $row = $st->fetch(PDO::FETCH_NUM);
    if ($row === false) {
        return ['DUNNO', null];
    }
    $limit = (int) ($row[0] ?? setting($db, 'daily_send_limit') ?? 0);
    if ($limit <= 0) {
        return ['DUNNO', null];
    }

    if ($recipients > $limit) {
        note("REJECT $user ($recipients recipients in one message, limit $limit)");
        return ['REJECT ' . strtr(texts(language($db))['reject_big'], [':limit' => (string) $limit]), null];
    }

    $day = (string) $db->query('SELECT CURDATE()')->fetchColumn();
    $add = $db->prepare(
        'INSERT INTO send_counters (email, day, cnt) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE cnt = IF(cnt + VALUES(cnt) <= ?, cnt + VALUES(cnt), cnt)'
    );
    $add->execute([$user, $day, $recipients, $limit]);
    if ($add->rowCount() > 0) {
        return ['DUNNO', null];
    }

    $st = $db->prepare('SELECT cnt FROM send_counters WHERE email = ? AND day = ?');
    $st->execute([$user, $day]);
    $sent = (int) $st->fetchColumn();
    note("REJECT $user ($sent + $recipients > $limit)");
    $lang   = language($db);
    $notice = null;
    if ((string) ($cfg['notify'] ?? '1') === '1') {
        try {
            $first = $db->prepare('UPDATE send_counters SET notified = 1 WHERE email = ? AND day = ? AND notified = 0');
            $first->execute([$user, $day]);
            $notice = $first->rowCount() === 1 ? ['limit' => $limit, 'sent' => $sent, 'lang' => $lang] : null;
        } catch (Throwable $e) {
            note('the notice to ' . $user . ' was not sent: ' . $e->getMessage());
        }
    }
    return ['REJECT ' . strtr(texts($lang)['reject_daily'], [':limit' => (string) $limit]), $notice];
}

/** @param array{limit:int,sent:int,lang:string} $notice */
function sendNotice(string $user, array $notice): void
{
    if (preg_match('/^[a-z0-9._+-]+@[a-z0-9.-]+$/D', $user) !== 1) {
        return;
    }
    $domain = substr((string) strrchr($user, '@'), 1);
    $tx     = texts($notice['lang']);
    $body   = strtr($tx['body'], [':sent' => (string) $notice['sent'], ':limit' => (string) $notice['limit'], ':domain' => $domain]);
    $mail   = "From: {$tx['from_name']} <no-reply@$domain>\n"
        . "To: <$user>\n"
        . 'Subject: =?UTF-8?B?' . base64_encode($tx['subject']) . "?=\n"
        . "MIME-Version: 1.0\n"
        . "Content-Type: text/plain; charset=UTF-8\n"
        . "Content-Transfer-Encoding: 8bit\n"
        . "Auto-Submitted: auto-replied\n"
        . "\n$body\n";
    $null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
    $p    = proc_open(SENDMAIL . ' -oi -f "" -- ' . escapeshellarg($user), [['pipe', 'r'], $null, $null], $pipes);
    if ($p === false) {
        note("the notice to $user was not sent: sendmail did not start");
        return;
    }
    fwrite($pipes[0], $mail);
    fclose($pipes[0]);
    if (proc_close($p) !== 0) {
        note("the notice to $user was not sent: sendmail failed");
    }
}

function respond(string $action): void
{
    fwrite(STDOUT, 'action=' . $action . "\n\n");
    fflush(STDOUT);
}

$cfg = @parse_ini_file(CONFIG_FILE);
if (!is_array($cfg)) {
    $cfg = [];
    note(CONFIG_FILE . ' is missing or unreadable: limit NOT enforced');
}

if (($argv[1] ?? '') === '--selftest') {
    try {
        $db = connect($cfg);
        $db->beginTransaction();
        decide($db, $cfg, 'selftest@localhost', 1);
        setting($db, 'daily_send_limit');
        $db->exec("INSERT INTO send_counters (email, day, cnt) VALUES ('selftest@localhost', CURDATE(), 1) ON DUPLICATE KEY UPDATE cnt = cnt");
        $db->exec("UPDATE send_counters SET notified = 0 WHERE email = 'selftest@localhost'");
        $db->rollBack();
        echo "selftest ok\n";
        exit(0);
    } catch (Throwable $e) {
        echo 'selftest failed: ' . $e->getMessage() . "\n";
        exit(1);
    }
}

$db    = null;
$attrs = [];
while (($line = fgets(STDIN)) !== false) {
    $line = rtrim($line, "\r\n");
    if ($line !== '') {
        [$k, $v]   = explode('=', $line, 2) + [1 => ''];
        $attrs[$k] = $v;
        continue;
    }

    $request    = $attrs['request'] ?? '';
    $user       = strtolower(trim($attrs['sasl_username'] ?? ''));
    $recipients = max(1, min(1000000, (int) ($attrs['recipient_count'] ?? 1)));
    $attrs      = [];
    if ($request !== 'smtpd_access_policy' || $user === '') {
        respond('DUNNO');
        continue;
    }

    $answer = 'DUNNO';
    $notice = null;
    do {
        $reused = $db instanceof PDO;
        try {
            $db ??= connect($cfg);
            [$answer, $notice] = decide($db, $cfg, $user, $recipients);
            break;
        } catch (Throwable $e) {
            $db = null;
            if (!$reused) {
                note("limit NOT enforced for $user: " . $e->getMessage());
            }
        }
    } while ($reused);
    respond($answer);

    if ($notice !== null) {
        sendNotice($user, $notice);
    }
}
