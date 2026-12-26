<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('MP_TEST_SERVER')) {
    http_response_code(404);
    exit;
}

/**
 * The server as the panel sees it through App\System\Shell: Fail2Ban, Postfix, Dovecot and the root helpers, with the
 * answers of Fail2Ban 1.1.0 and Dovecot 2.4.1. Also catches mail, CAPTCHA questions and syslog lines. The state is one file,
 * shared by the suite and the test server.
 *
 *     $sys = new FakeSystem(tmpDir('system'));
 *     $sys->install();                                    in this process, after bootApp()
 *     Demo::serve([], ROOT, $sys->prepend());             on the test server
 *     $sys->ban('panel-tempban', '203.0.113.7', 3600);    $sys->bans('dovecot');    $sys->fail('fail2ban-client', 255);
 *     $sys->calls();                                      the command lines since the last call
 */
final class FakeSystem
{
    public const JAILS = ['dovecot', 'mailpanel-portal', 'panel-permaban', 'panel-tempban', 'postfix-sasl', 'recidive'];

    private string $file;

    public function __construct(private string $dir, ?array $jails = null)
    {
        $this->file = $dir . '/state.json';
        if ($jails !== null || !is_file($this->file)) {
            $this->save(['jails' => array_fill_keys($jails ?? self::JAILS, []), 'calls' => [], 'fail' => [], 'mail' => [], 'syslog' => [], 'captcha' => [],
                         'captcha_answer' => null, 'mailboxes' => [], 'quarantine' => [], 'quota' => [], 'scan' => [], 'who' => [],
                         'postfix' => ['15', '10', '10'], 'submission' => []]);
        }
    }

    private function load(): array
    {
        return json_decode((string) file_get_contents($this->file), true);
    }

    private function save(array $state): void
    {
        file_put_contents($this->file, json_encode($state), LOCK_EX);
    }

    /** Reads or changes a part of the state: jails, mailboxes, quarantine, quota, scan, who, postfix, submission, captcha_answer. */
    public function state(string $part, mixed $value = null): mixed
    {
        $s = $this->load();
        if (func_num_args() > 1) {
            $s[$part] = $value;
            $this->save($s);
        }
        return $s[$part];
    }

    public function jailFile(): string
    {
        return $this->dir . '/jail.local';
    }

    /** $seconds = null: for good. */
    public function ban(string $jail, string $ip, ?int $seconds = null): void
    {
        $s = $this->load();
        $s['jails'][$jail][$ip] = [time(), $seconds ?? -1];
        $this->save($s);
    }

    /** @return string[] */
    public function bans(string $jail): array
    {
        return array_map('strval', array_keys($this->load()['jails'][$jail] ?? []));
    }

    /** Commands that begin with $command answer with this code from now on; $code = null: normal again. */
    public function fail(string $command, ?int $code = 255, string $out = ''): void
    {
        $s = $this->load();
        unset($s['fail'][$command]);
        if ($code !== null) {
            $s['fail'][$command] = [$code, $out];
        }
        $this->save($s);
    }

    /** @return string[] command lines (without "sudo -n"), mails, syslog lines or CAPTCHA questions since the last call */
    public function calls(string $what = 'calls'): array
    {
        $s = $this->load();
        [$out, $s[$what]] = [$s[$what], []];
        $this->save($s);
        return $out;
    }

    public function note(string $what, mixed $entry): void
    {
        if (!is_file($this->file)) {
            return;
        }
        $s = $this->load();
        $s[$what][] = $entry;
        $this->save($s);
    }

    public function install(): void
    {
        App\System\Shell::$fake = $this->run(...);
        App\Support\Mailer::$transport = function (string $to, string $subject, string $body): bool {
            $this->note('mail', [$to, $subject, $body]);
            return true;
        };
        App\Security\Captcha::$transport = $this->captcha(...);
        self::catchSyslog($this);
    }

    private static function catchSyslog(self $sys): void
    {
        $GLOBALS['mp_test_system'] = $sys;
        if (!function_exists('App\Support\syslog')) {
            eval('namespace App\Support;
                function openlog(...$a): bool { return true; }
                function closelog(): bool { return true; }
                function syslog(int $level, string $line): bool { $GLOBALS["mp_test_system"]->note("syslog", $line); return true; }');
        }
    }

    /** PHP for the test server: sets the same hooks when the application loads the class, and catches syslog(). */
    public function prepend(): string
    {
        return 'defined("MP_TEST_SERVER") || define("MP_TEST_SERVER", true);' . "\n"
            . 'require_once ' . var_export(str_replace('\\', '/', __FILE__), true) . ";\n"
            . 'FakeSystem::hook(' . var_export($this->dir, true) . ', $_SERVER["DOCUMENT_ROOT"] . "/app/src/");' . "\n";
    }

    /** The same for a command-line job of the application: php -d auto_prepend_file=<this file> app/cli/... */
    public function prependFile(string $root = ROOT): string
    {
        $file = $this->dir . '/prepend.php';
        file_put_contents($file, "<?php\nrequire_once " . var_export(str_replace('\\', '/', __FILE__), true) . ";\n"
            . 'FakeSystem::hook(' . var_export($this->dir, true) . ', ' . var_export($root . '/app/src/', true) . ");\n");
        return $file;
    }

    public static function hook(string $dir, string $src): void
    {
        $sys = new self($dir);
        self::catchSyslog($sys);
        spl_autoload_register(static function (string $class) use ($sys, $src): void {
            if (in_array($class, ['App\System\Shell', 'App\Support\Mailer', 'App\Security\Captcha'], true)) {
                require $src . str_replace(['App\\', '\\'], ['', '/'], $class) . '.php';
                match ($class) {
                    'App\System\Shell'     => App\System\Shell::$fake = $sys->run(...),
                    'App\Support\Mailer'   => App\Support\Mailer::$transport = static function (string $to, string $subject, string $body) use ($sys): bool {
                        $sys->note('mail', [$to, $subject, $body]);
                        return true;
                    },
                    'App\Security\Captcha' => App\Security\Captcha::$transport = $sys->captcha(...),
                };
            }
        });
    }

    /** The provider's answer: state captcha_answer (null = no answer). */
    public function captcha(string $url, array $fields): ?array
    {
        $this->note('captcha', ['url' => $url] + $fields);
        return $this->load()['captcha_answer'];
    }

    /**
     * @param string[] $args
     * @return array{code:int,out:string[]}
     */
    public function run(array $args, ?string $stdin = null): array
    {
        if (array_slice($args, 0, 2) === ['sudo', '-n']) {
            $args = array_slice($args, 2);
        }
        $line = implode(' ', $args);
        $this->note('calls', $line);
        foreach ($this->load()['fail'] as $command => [$code, $out]) {
            if ($line === $command || str_starts_with($line, $command . ' ')) {
                return ['code' => $code, 'out' => $out === '' ? [] : explode("\n", $out)];
            }
        }
        $command = basename((string) array_shift($args));
        [$code, $out] = match ($command) {
            'fail2ban-client'           => $this->fail2ban($args),
            'mailpanel-f2b-apply'       => $this->jailLocal((string) $stdin),
            'update-postfix-limits.sh'  => $this->limits($args),
            'postconf'                  => $this->postconf($args),
            'doveadm'                   => $this->doveadm($args),
            'mailpanel-delete-user.sh'  => $this->deleteMailbox($args),
            'mailpanel-restore-user.sh' => $this->restoreMailbox($args),
            'mailpanel-scan.sh'         => [0, $this->load()['scan'][$args[2] ?? ''] ?? ''],
            'mailpanel-check'           => [0, ''],
            'php', 'php.exe'            => [0, 'Successfully deleted.'],
            default                     => [127, "$command: command not found"],
        };
        return ['code' => $code, 'out' => $out === '' ? [] : explode("\n", rtrim($out, "\n"))];
    }

    /** @return array{0:int,1:string} */
    private function fail2ban(array $a): array
    {
        $s    = $this->load();
        $time = static fn(int $t): string => date('Y-m-d H:i:s', $t);
        $jail = match ($a[0] ?? '') {
            'status', 'set', 'get' => $a[1] ?? null,
            default => null,
        };
        if ($jail !== null && !isset($s['jails'][$jail])) {
            return [255, "Sorry but the jail '$jail' does not exist"];
        }
        $list = static fn(array $ips): string => '[' . implode(', ', array_map(static fn($ip): string => "'$ip'", $ips)) . ']';
        if ($a === ['ping']) {
            return [0, 'Server replied: pong'];
        }
        if ($a === ['status']) {
            return [0, "Status\n|- Number of jail:\t" . count($s['jails']) . "\n`- Jail list:\t" . implode(', ', array_keys($s['jails']))];
        }
        if ($a === ['banned']) {
            $jails = [];
            foreach ($s['jails'] as $name => $ips) {
                $jails[] = "{'$name': " . $list(array_keys($ips)) . '}';
            }
            return [0, '[' . implode(', ', $jails) . ']'];
        }
        if ($a[0] === 'banned' && count($a) === 2) {
            return [0, '[' . $list(array_keys(array_filter($s['jails'], static fn(array $ips): bool => isset($ips[$a[1]])))) . ']'];
        }
        if ($a[0] === 'unban' && count($a) === 2) {
            $n = 0;
            foreach ($s['jails'] as $name => $ips) {
                $n += isset($ips[$a[1]]) ? 1 : 0;
                unset($s['jails'][$name][$a[1]]);
            }
            $this->save($s);
            return [0, (string) $n];
        }
        if ($a[0] === 'status') {
            $ips = array_keys($s['jails'][$jail]);
            return [0, "Status for the jail: $jail\n|- Filter\n|  |- Currently failed:\t0\n|  |- Total failed:\t0\n|  `- File list:\t/var/log/mail.log\n`- Actions\n"
                . "   |- Currently banned:\t" . count($ips) . "\n   |- Total banned:\t" . count($ips) . "\n   `- Banned IP list:\t" . implode(' ', $ips)];
        }
        if ($a[0] === 'get' && array_slice($a, 2) === ['banip', '--with-time']) {
            $out = '';
            foreach ($s['jails'][$jail] as $ip => [$from, $sec]) {
                $out .= "$ip \t" . $time($from) . " + $sec = " . ($sec < 0 ? '9999-12-31 23:59:59' : $time($from + $sec)) . "\n";
            }
            return [0, $out];
        }
        if ($a[0] === 'set' && count($a) === 4 && in_array($a[2], ['banip', 'unbanip'], true)) {
            $new = isset($s['jails'][$jail][$a[3]]) === ($a[2] === 'unbanip');
            if ($a[2] === 'banip') {
                $s['jails'][$jail][$a[3]] ??= [time(), match ($jail) { 'panel-permaban' => -1, 'panel-tempban' => 7776000, default => 600 }];
            } else {
                unset($s['jails'][$jail][$a[3]]);
            }
            $this->save($s);
            return [0, $new ? '1' : '0'];
        }
        return [255, 'NOK: invalid command'];
    }

    /** @return array{0:int,1:string} */
    private function jailLocal(string $new): array
    {
        $old = is_file($this->jailFile()) ? (string) file_get_contents($this->jailFile()) : '';
        if ($new === $old) {
            return [0, 'unchanged'];
        }
        $changed = count(array_diff_assoc(explode("\n", $new), explode("\n", $old)));
        file_put_contents($this->jailFile(), $new);
        return [0, "saved and reloaded ($changed changes)"];
    }

    /** @return array{0:int,1:string} */
    private function limits(array $a): array
    {
        $part = ($a[0] ?? '') === 'submission' ? 'submission' : 'postfix';
        $n    = $part === 'submission' ? array_slice($a, 1) : $a;
        if (count($n) !== 3 || preg_grep('/^\d{1,6}$/D', $n) !== $n) {
            return [1, 'Inputs must be integers'];
        }
        $this->state($part, $n);
        return [0, 'Postfix limits updated'];
    }

    /** @return array{0:int,1:string} */
    private function postconf(array $a): array
    {
        $names = ['smtpd_client_message_rate_limit', 'smtpd_client_connection_rate_limit', 'smtpd_client_connection_count_limit'];
        if (($a[0] ?? '') === '-h') {
            $values = array_combine($names, $this->load()['postfix']);
            return [0, implode("\n", array_map(static fn(string $n): string => $values[$n] ?? '', array_slice($a, 1)))];
        }
        $out = '';
        foreach ($this->load()['submission'] as $i => $v) {
            $out .= "submission/inet/$names[$i] = $v\n";
        }
        return [0, $out];
    }

    /** @return array{0:int,1:string} */
    private function doveadm(array $a): array
    {
        $s    = $this->load();
        $user = (string) end($a);
        if (in_array('quota', $a, true)) {
            [$used, $limit, $msgs] = $s['quota'][$user] ?? [null, null, null];
            return $used === null ? [67, "doveadm($user): Error: User doesn't exist"]
                : [0, "Quota name=User quota Type=STORAGE Value=$used Limit=$limit %=" . ($limit > 0 ? intdiv($used * 100, $limit) : 0)
                    . "\nQuota name=User quota Type=MESSAGE Value=$msgs Limit=- %=0"];
        }
        if (in_array('who', $a, true)) {
            return [0, "username\t#\tproto\t(pids)\t(ips)\n" . implode("\n", $s['who'])];
        }
        return [0, $a[0] === 'kick' ? 'kicked connections from the following users:' . "\n" . $user : '1 cache entries flushed'];
    }

    /** @return array{0:int,1:string} */
    private function deleteMailbox(array $a): array
    {
        if (count($a) !== 1 || filter_var($a[0], FILTER_VALIDATE_EMAIL) === false) {
            return [1, 'Invalid email format'];
        }
        $s = $this->load();
        if (!in_array($a[0], $s['mailboxes'], true)) {
            return [4, "Mailbox not found: $a[0]"];
        }
        $s['mailboxes']    = array_values(array_diff($s['mailboxes'], [$a[0]]));
        $s['quarantine'][] = [$a[0], date('YmdHis'), '2048', (string) (time() + 30 * 86400)];
        $this->save($s);
        return [0, 'Success'];
    }

    /** @return array{0:int,1:string} */
    private function restoreMailbox(array $a): array
    {
        $s = $this->load();
        if ($a === ['list']) {
            return [0, implode("\n", array_map(static fn(array $q): string => implode("\t", $q), $s['quarantine']))];
        }
        if (count($a) !== 2) {
            return [1, 'Invalid arguments'];
        }
        foreach ($s['quarantine'] as $i => $q) {
            if ([$q[0], $q[1]] === $a) {
                unset($s['quarantine'][$i]);
                $s['quarantine']  = array_values($s['quarantine']);
                $s['mailboxes'][] = $a[0];
                $this->save($s);
                return [0, 'Success'];
            }
        }
        return [2, 'Not in the quarantine'];
    }
}
