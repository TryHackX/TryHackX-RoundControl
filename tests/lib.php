<?php
declare(strict_types=1);

/**
 * Shared by every suite: include it first, end the suite with finish(). A PHP warning, notice or deprecation, also in a
 * child process and on the test server, fails the suite. Suites run alone (php tests/db_login_test.php) or together
 * (php tests/run.php).
 *
 * Environment:
 *   MP_TEST_DB_DSN, MP_TEST_DB_USER, MP_TEST_DB_PASS   administrator of a scratch MariaDB server, for example
 *                                                      mysql:host=127.0.0.1;port=3308 (not set = database suites skipped)
 *   MP_TEST_DB_ACCOUNT_HOST                            host part of the scratch accounts (default localhost, % for a container)
 *   MP_TEST_REQUIRE_DB=1                               no database = failure instead of a skip
 *   MP_TEST_VERBOSE=1                                  print every check
 *
 * Ctrl+C and SIGTERM still clean up. After a hard kill remove by hand: databases LIKE 'mp\_test\_%', accounts LIKE
 * 'mp\_t\_%' and the directories <system temp>/mp_test_*.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/fakes.php';

define('ROOT', str_replace('\\', '/', dirname(__DIR__)));
define('VERBOSE', getenv('MP_TEST_VERBOSE') === '1');

final class Suite
{
    public static int $pass = 0;
    public static int $fail = 0;
    public static int $skip = 0;
    /** @var array<int,string> */
    public static array $fails = [];
    public static bool $finished = false;
    public static string $skipped = '';
    public static string $tmp = '';
    /** Set by run.php and mutations.php: exit code, no summary of checks. */
    public static ?int $tool = null;
    /** @var array<int,callable> */
    public static array $cleanup = [];
    /** @var array<string,true> */
    public static array $seenErrors = [];
}

/* ---------------------------------------------------------------- checks */

function group(string $name): void
{
    echo "\n# $name\n";
}

function ok(bool $cond, string $label): bool
{
    $label = str_replace(["\r", "\n"], ['\r', '\n'], $label);
    if ($cond) {
        Suite::$pass++;
    } else {
        Suite::$fail++;
        Suite::$fails[] = $label;
    }
    if (VERBOSE) {
        echo $cond ? '  ok    ' : '  FAIL  ', $label, "\n";
    }
    return $cond;
}

function eq(mixed $got, mixed $want, string $label): bool
{
    return ok($got === $want, $label . ($got === $want ? '' : ' (got=' . show($got) . ' want=' . show($want) . ')'));
}

function show(mixed $v): string
{
    $s = (string) preg_replace('/\s+/', ' ', var_export($v, true));
    return strlen($s) > 600 ? substr($s, 0, 600) . '…' : $s;
}

/** $checks: how many checks are left out (counted as skipped, never as passed). */
function skip(string $why, int $checks): void
{
    Suite::$skip += $checks;
    echo "  SKIP ($checks " . ($checks === 1 ? 'check' : 'checks') . "): $why\n";
}

function seen(): int
{
    return Suite::$pass + Suite::$fail + Suite::$skip;
}

/** The number of checks a skip() declares must stay true: the block calls this at its end. */
function blockSize(int $start, int $declared, string $block): void
{
    $ran = seen() - $start;
    if ($ran !== $declared) {
        ok(false, "$block: ran $ran checks but its skip() counts $declared");
    }
}

/** $checks: fail when the suite ran a different number of checks. */
function finish(?int $checks = null): never
{
    if ($checks !== null) {
        blockSize(0, $checks, basename((string) $_SERVER['SCRIPT_NAME']));
    }
    Suite::$finished = true;
    exit(0);
}

function skipSuite(string $why): never
{
    Suite::$skipped  = $why;
    Suite::$finished = true;
    exit(0);
}

/* ---------------------------------------------------------------- PHP errors, interrupts, clean-up, summary */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
umask(0077);

set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if ((error_reporting() & $no) === 0) {
        return false;
    }
    $kind = match ($no) {
        E_DEPRECATED, E_USER_DEPRECATED => 'Deprecated',
        E_NOTICE, E_USER_NOTICE => 'Notice',
        default => 'Warning',
    };
    phpError("$kind: $msg @ " . str_replace([ROOT . '/', '\\'], ['', '/'], str_replace('\\', '/', $file)) . ":$line");
    return true;
});

set_exception_handler(static function (Throwable $e): void {
    ok(false, 'EXCEPTION: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    Suite::$finished = true;
});

function phpError(string $what): void
{
    if (!isset(Suite::$seenErrors[$what])) {
        Suite::$seenErrors[$what] = true;
        ok(false, 'PHP ' . $what);
    }
}

/** PHP errors that child processes and test servers wrote to their log since the last call. */
function phpLogErrors(): void
{
    static $offset = 0;
    $log = Suite::$tmp . '/php-errors.log';
    if (Suite::$tmp === '' || !is_file($log)) {
        return;
    }
    $text = (string) file_get_contents($log, false, null, $offset);
    $offset += strlen($text);
    $text    = str_replace("\r\n", "\n", $text);
    if (preg_match_all('/^(?:\[[^\]]*\] )?PHP ((?:[A-Z][a-z]+ )*(?:[Ww]arning|Notice|Deprecated|[Ee]rror)): +(.*)$/m', $text, $m, PREG_SET_ORDER) > 0) {
        foreach ($m as $x) {
            phpError($x[1] . ': ' . str_replace('\\', '/', $x[2]) . ' (child process or test server)');
        }
    }
}

/** Ctrl+C, SIGTERM and SIGHUP end the suite through exit(), so the clean-up runs; $ignore: not while it runs. */
function onInterrupt(bool $ignore = false): void
{
    if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) {
            pcntl_signal($sig, $ignore ? SIG_IGN : static function (int $no): void {
                Suite::$fails[] = "interrupted by signal $no";
                Suite::$fail++;
                finish();
            });
        }
    } elseif (function_exists('sapi_windows_set_ctrl_handler')) {
        sapi_windows_set_ctrl_handler($ignore ? static function (int $event): void {} : static function (int $event): void {
            Suite::$fails[] = 'interrupted';
            Suite::$fail++;
            finish();
        });
    }
}
onInterrupt();

register_shutdown_function(static function (): void {
    onInterrupt(true);
    $e = error_get_last();
    if ($e !== null && ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR)) !== 0) {
        ok(false, 'PHP Fatal error: ' . $e['message'] . ' @ ' . basename($e['file']) . ':' . $e['line']);
    } elseif (!Suite::$finished) {
        ok(false, 'the suite ended before finish(): an exit() in the code under test');
    }
    phpLogErrors();
    foreach (array_reverse(Suite::$cleanup) as $f) {
        try {
            $f();
        } catch (Throwable $x) {
            fwrite(STDERR, 'cleanup: ' . $x->getMessage() . "\n");
        }
    }
    if (Suite::$tmp !== '') {
        rmScratch(Suite::$tmp);
    }
    if (Suite::$tool !== null) {
        foreach (Suite::$fails as $f) {
            echo "FAIL: $f\n";
        }
        exit(Suite::$fail === 0 ? Suite::$tool : 1);
    }
    echo "\n";
    foreach (Suite::$fails as $f) {
        echo "  FAIL: $f\n";
    }
    echo Suite::$skipped !== '' && Suite::$fail === 0 && seen() === 0
        ? 'SKIPPED: ' . Suite::$skipped . "\n"
        : (Suite::$fail === 0 ? 'OK' : 'FAILED') . ': ' . Suite::$pass . ' passed, ' . Suite::$fail . ' failed, ' . Suite::$skip . " skipped\n";
    exit(Suite::$fail === 0 ? 0 : 1);
});

/** Runs before the scratch directory is removed, last added first. */
function atExit(callable $f): void
{
    Suite::$cleanup[] = $f;
}

/* ---------------------------------------------------------------- files */

function suffix(): string
{
    static $s = null;
    if ($s === null) {
        $env = (string) getenv('MP_TEST_SUFFIX');
        $s = preg_match('/^[0-9a-f]{6,16}$/D', $env) === 1 ? $env : bin2hex(random_bytes(4));
    }
    return $s;
}

/** The suite's scratch directory (removed at the end), or a directory in it. */
function tmpDir(string $sub = ''): string
{
    if (Suite::$tmp === '') {
        $dir = str_replace('\\', '/', sys_get_temp_dir()) . '/mp_test_' . suffix();
        if (!mkdir($dir, 0700, true)) {
            throw new RuntimeException("cannot create $dir");
        }
        Suite::$tmp = $dir;
    }
    $dir = Suite::$tmp . ($sub === '' ? '' : '/' . $sub);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    return $dir;
}

function putFile(string $path, string $content, int $mode = 0644): string
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    if (file_put_contents($path, $content) !== strlen($content)) {
        throw new RuntimeException("cannot write $path");
    }
    chmod($path, $mode);
    return $path;
}

function rmTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        if (!@unlink($path)) {
            @chmod($path, 0666);
            @unlink($path) || @rmdir($path);
        }
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    @chmod($path, 0777);
    foreach (scandir($path) ?: [] as $f) {
        if ($f !== '.' && $f !== '..') {
            rmTree("$path/$f");
        }
    }
    @rmdir($path);
}

/** The same for a scratch directory: Windows keeps one as long as a process in the background still stands in it. */
function rmScratch(string $dir): void
{
    for ($i = 0; $i < 120 && is_dir($dir); $i++) {
        if ($i > 0) {
            usleep(100000);
        }
        rmTree($dir);
        clearstatcache();
    }
}

/** Copies files and directories of the repository; $skip: names left out wherever they are. */
function copyRepo(string $to, array $paths, array $skip = ['.git']): string
{
    foreach ($paths as $p) {
        $from = ROOT . '/' . $p;
        if (is_file($from)) {
            putFile("$to/$p", (string) file_get_contents($from));
            continue;
        }
        foreach (scandir($from) ?: throw new RuntimeException("no $p in the repository") as $f) {
            if ($f !== '.' && $f !== '..' && !in_array($f, $skip, true)) {
                copyRepo($to, [ltrim("$p/$f", '/')], $skip);
            }
        }
    }
    return $to;
}

/** A file of the repository, with LF line ends. */
function repoFile(string $path): string
{
    $text = file_get_contents(ROOT . '/' . $path);
    if ($text === false) {
        throw new RuntimeException("no file $path in the repository");
    }
    return str_replace("\r\n", "\n", $text);
}

/** A text of the interface, with its :parameters as they stand in app/lang. */
function say(string $key, string $lang = 'pl'): string
{
    static $all = [];
    if (!isset($all[$lang])) {
        $all[$lang] = [];
        foreach (glob(ROOT . "/app/lang/$lang/*.php") ?: [] as $f) {
            $all[$lang] += require $f;
        }
    }
    return $all[$lang][$key] ?? throw new RuntimeException("no text $key in app/lang/$lang");
}

/** Does $text contain this message of the interface, whatever its parameters? So a test names a message, not its wording. */
function says(mixed $text, string $key, string $lang = 'pl'): bool
{
    $message = say($key, $lang);
    if (strlen((string) preg_replace('/:[a-z][a-z0-9_]*/', '', $message)) < 6) {
        throw new RuntimeException("$key is nothing but parameters");
    }
    return is_string($text) && preg_match('~' . preg_replace('/\\\\:[a-z][a-z0-9_]*/', '.{0,600}?', preg_quote($message, '~')) . '~su', $text) === 1;
}

/** The panel's JavaScript: the modules of assets/panel/, or the one file before them. @return string[] */
function panelScripts(): array
{
    $modules = array_map(static fn(string $f): string => 'assets/panel/' . basename($f), glob(ROOT . '/assets/panel/*.js') ?: []);
    return $modules !== [] ? $modules : ['assets/panel.js'];
}

/* ---------------------------------------------------------------- processes */

/** The PHP that runs this suite, with a configuration of its own: no Xdebug, errors to the suite's log. */
function phpCmd(string ...$args): array
{
    return [PHP_BINARY, '-n', '-c', phpIni(), ...$args];
}

/** The same as one quoted string, for a command line inside a script under test. */
function phpShell(string $script): string
{
    return implode(' ', array_map(static fn(string $a): string => '"' . $a . '"', phpCmd($script)));
}

function phpIni(): string
{
    static $file = null;
    if ($file !== null) {
        return $file;
    }
    $dir = str_replace('\\', '/', rtrim((string) ini_get('extension_dir'), '/\\'));
    if (preg_match('~^([A-Za-z]:)?/~', $dir) !== 1) {
        $dir = str_replace('\\', '/', dirname(PHP_BINARY)) . '/' . $dir;
    }
    $ini = "extension_dir=\"$dir\"\n";
    foreach (get_loaded_extensions() as $e) {
        $e = strtolower($e);
        if (!in_array($e, ['xdebug', 'pcov'], true) && is_file($dir . '/' . (PHP_OS_FAMILY === 'Windows' ? "php_$e.dll" : "$e.so"))) {
            $ini .= "extension=$e\n";
        }
    }
    $tmp = tmpDir();
    $ini .= "error_reporting=32767\ndisplay_errors=0\ndisplay_startup_errors=0\nlog_errors=1\nerror_log=\"$tmp/php-errors.log\"\nhtml_errors=0\n"
        . "date.timezone=UTC\nmemory_limit=256M\nopcache.enable=0\nopcache.enable_cli=0\n"
        . 'sys_temp_dir="' . tmpDir('tmp') . "\"\n" . 'upload_tmp_dir="' . tmpDir('tmp') . "\"\n"
        . 'session.save_path="' . tmpDir('sessions') . "\"\nsession.serialize_handler=php_serialize\n";
    return $file = putFile($tmp . '/php.ini', $ini);
}

/** The current environment with $env in it; on Windows PATH and Path are one name. */
function envWith(array $env): array
{
    $now = getenv();
    if (PHP_OS_FAMILY === 'Windows') {
        $names = array_map('strtoupper', array_keys($env));
        $now   = array_filter($now, static fn($k): bool => !in_array(strtoupper((string) $k), $names, true), ARRAY_FILTER_USE_KEY);
    }
    return $env + $now;
}

/**
 * $env: added to the current environment.
 *
 * @return array{0:int,1:string,2:string,3:string} exit code, both outputs together (trimmed), stdout, stderr
 */
function runProc(array $cmd, string $stdin = '', array $env = [], ?string $cwd = null): array
{
    static $n = 0;
    $base = tmpDir('proc') . '/' . ++$n;
    file_put_contents("$base.in", $stdin);
    $p = proc_open($cmd, [['file', "$base.in", 'r'], ['file', "$base.out", 'w'], ['file', "$base.err", 'w']], $pipes, $cwd,
        $env === [] ? null : envWith($env));
    $rc  = is_resource($p) ? proc_close($p) : -1;
    $out = (string) file_get_contents("$base.out");
    $err = (string) file_get_contents("$base.err");
    foreach (['in', 'out', 'err'] as $x) {
        @unlink("$base.$x");
    }
    return [$rc, trim($out . $err), $out, $err];
}

function runPhp(array $args, string $stdin = '', array $env = [], ?string $cwd = null): array
{
    return runProc(phpCmd(...$args), $stdin, $env, $cwd);
}

function bashPath(): ?string
{
    if (PHP_OS_FAMILY !== 'Windows') {
        return 'bash';
    }
    foreach (['C:/Program Files/Git/bin/bash.exe', 'C:/Program Files/Git/usr/bin/bash.exe', 'C:/Program Files (x86)/Git/bin/bash.exe'] as $b) {
        if (is_file($b)) {
            return $b;
        }
    }
    return null;
}

/** For a suite of shell scripts: without bash its $checks are skipped. */
function needBash(int $checks): string
{
    $bash = bashPath();
    if ($bash === null) {
        skip('no bash', $checks);
        finish();
    }
    return $bash;
}

/** A path as Git Bash writes it (C:/x -> /c/x); unchanged elsewhere. */
function posix(string $path): string
{
    $path = str_replace('\\', '/', $path);
    return preg_match('~^([A-Za-z]):/(.*)$~', $path, $m) === 1 ? '/' . strtolower($m[1]) . '/' . $m[2] : $path;
}

/** A shell script of the repository with NAME="value" lines replaced; a name that is not there exactly once is an error. */
function shellScript(string $path, array $values): string
{
    $text = repoFile($path);
    foreach ($values as $name => $value) {
        $text = (string) preg_replace_callback('/^' . preg_quote($name, '/') . '=.*$/m', static fn(): string => "$name=\"$value\"", $text, -1, $n);
        if ($n !== 1) {
            throw new RuntimeException("$path: $n lines $name=, expected one");
        }
    }
    return $text;
}

function isRoot(): bool
{
    return function_exists('posix_geteuid') && posix_geteuid() === 0;
}

/** A port no other suite uses, reserved until this one ends: PHP's server on Windows would share a taken one silently. */
function freePort(): int
{
    for ($i = 0; $i < 200; $i++) {
        $port = random_int(20000, 45000);
        $file = sys_get_temp_dir() . "/mp_test_port_$port.lock";
        $lock = @fopen($file, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            continue;
        }
        atExit(static function () use ($lock, $file): void {
            fclose($lock);
            @unlink($file);
        });
        $sock = @stream_socket_server("tcp://127.0.0.1:$port");
        if ($sock !== false) {
            fclose($sock);
            return $port;
        }
    }
    throw new RuntimeException('no free port');
}

/* ---------------------------------------------------------------- the application in this process */

/** @param array<string,string> $env */
function appEnv(array $env, string $file = 'app.env'): string
{
    $text = '';
    foreach ($env as $k => $v) {
        $text .= $k . '="' . $v . "\"\n";
    }
    return putFile(tmpDir() . '/' . $file, $text, 0600);
}

/** @param array<string,string> $env */
function bootApp(array $env): void
{
    putenv('MAILPANEL_ENV_FILE=' . appEnv($env));
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REMOTE_ADDR']    = '203.0.113.50';
    $_SESSION = ['csrf' => 'TESTTOKEN'];
    require_once ROOT . '/app/bootstrap.php';
}

/** One portal action, as portal.php runs it. */
function portal(string $action, array $post, string $ip = '203.0.113.50'): array
{
    $_SERVER['REMOTE_ADDR'] = $ip;
    $_POST = $post + ['_csrf' => 'TESTTOKEN'];
    return (new App\Portal\PortalController())->handle($action);
}

/** One panel form of the signed-in administrator; $post holds the action's own field. */
function panel(array $post): App\Panel\ActionResult
{
    $_POST = $post;
    return (new App\Panel\PanelController())->perform();
}

/** An administrator session in this process. */
function asAdmin(ScratchDb $db, string $email): void
{
    $row = $db->row('SELECT id, pwd_hash FROM panel_admins WHERE email = ?', [$email]);
    $_SESSION['admin_id']       = (int) $row['id'];
    $_SESSION['admin_username'] = $email;
    $_SESSION['admin_fp']       = hash('sha256', $row['pwd_hash']);
    $_SESSION['admin_login_at'] = time();
    $_SESSION['reauth_fail']    = 0;
}

/* ---------------------------------------------------------------- suites side by side (run.php, mutations.php) */

const SUITE_TIMEOUT = 300;

function cpus(): int
{
    $n = (int) getenv('NUMBER_OF_PROCESSORS');
    if ($n < 1 && is_readable('/proc/cpuinfo')) {
        $n = substr_count((string) file_get_contents('/proc/cpuinfo'), "processor\t:");
    }
    return max(2, $n);
}

/**
 * Runs suites in processes of their own, at most $jobs at once. A task gets the number of its slot and yields
 * [suite, root of the tree it runs in]; each yield gives back suiteResult() + ['out' => string, 'time' => float].
 *
 * @param array<int,callable(int):Generator> $tasks
 */
function sideBySide(array $tasks, int $jobs): void
{
    $running = [];
    atExit(static function () use (&$running): void {
        foreach ($running as $r) {
            if (PHP_OS_FAMILY !== 'Windows') {
                proc_terminate($r['proc'], SIGTERM);
            }
        }
        foreach ($running as $r) {
            for ($i = 0; $i < 150 && ($st = proc_get_status($r['proc']))['running']; $i++) {
                usleep(100000);
            }
            if ($st['running']) {
                killSuite($r, $st['pid']);
            }
            proc_close($r['proc']);
        }
        $running = [];
    });
    while ($tasks !== [] || $running !== []) {
        for ($slot = 0; $slot < $jobs; $slot++) {
            while (!isset($running[$slot]) && $tasks !== []) {
                $task = array_shift($tasks)($slot);
                if ($task->valid()) {
                    $running[$slot] = ['task' => $task] + startSuite(...$task->current());
                }
            }
        }
        foreach ($running as $slot => $r) {
            $st = proc_get_status($r['proc']);
            if ($st['running']) {
                if (microtime(true) - $r['from'] < SUITE_TIMEOUT) {
                    continue;
                }
                killSuite($r, $st['pid']);
                $st['exitcode'] = -1;
            }
            unset($running[$slot]);
            proc_close($r['proc']);
            $out  = (string) file_get_contents($r['log']);
            $time = microtime(true) - $r['from'];
            $r['task']->send(suiteResult($out, $st['exitcode'], $time) + ['out' => $out, 'time' => $time]);
            if ($r['task']->valid()) {
                $running[$slot] = ['task' => $r['task']] + startSuite(...$r['task']->current());
            }
        }
        usleep(20000);
    }
}

/** @return array{proc:resource,log:string,from:float,suffix:string} */
function startSuite(string $suite, string $root = ROOT): array
{
    $suffix = bin2hex(random_bytes(4));
    $log    = tmpDir('run') . "/$suite.$suffix.log";
    $null   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc   = proc_open(phpCmd('-d', 'display_errors=1', '-d', 'display_startup_errors=1', '-d', 'log_errors=0', '-d', 'sys_temp_dir=' . sys_get_temp_dir(),
        "$root/tests/{$suite}_test.php"),
        [['file', $null, 'r'], ['file', $log, 'w'], ['redirect', 1]], $pipes, $root, envWith(['MP_TEST_SUFFIX' => $suffix]));
    if (!is_resource($proc)) {
        throw new RuntimeException("cannot start $suite");
    }
    return ['proc' => $proc, 'log' => $log, 'from' => microtime(true), 'suffix' => $suffix];
}

/** A suite that hangs: the process with its test server, then what it left behind. */
function killSuite(array $r, int $pid): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        exec("taskkill /F /T /PID $pid >NUL 2>&1");
    } else {
        proc_terminate($r['proc'], SIGTERM);
        for ($i = 0; $i < 100 && proc_get_status($r['proc'])['running']; $i++) {
            usleep(100000);
        }
        proc_terminate($r['proc'], SIGKILL);
    }
    $dir = str_replace('\\', '/', sys_get_temp_dir()) . '/mp_test_' . $r['suffix'];
    foreach (glob("$dir/server*/server.pid") ?: [] as $f) {
        $server = (int) file_get_contents($f);
        PHP_OS_FAMILY === 'Windows' ? exec("taskkill /F /T /PID $server >NUL 2>&1") : posix_kill($server, SIGKILL);
    }
    rmScratch($dir);
    try {
        ScratchDb::drop(new PDO((string) getenv('MP_TEST_DB_DSN'), (string) getenv('MP_TEST_DB_USER') ?: 'root', (string) getenv('MP_TEST_DB_PASS')), $r['suffix']);
    } catch (Throwable) {
    }
}

/** @return array{state:string,text:string,notes:string[],fails:string[],n:array{0:int,1:int,2:int}} */
function suiteResult(string $out, int $code, float $time): array
{
    preg_match_all('/^  FAIL: (.*)$/m', $out, $f);
    preg_match_all('/^  (SKIP \(\d+ checks?\): .*)$/m', $out, $k);
    $fails = $f[1];
    if (preg_match_all('/^(?:PHP )?((?:Warning|Notice|Deprecated|Fatal error|Parse error): .*)$/m', $out, $e) > 0) {
        array_push($fails, ...array_unique($e[1]));
    }
    if (preg_match('/^SKIPPED: (.*)$/m', $out, $m) === 1 && $code === 0 && $fails === []) {
        return ['state' => 'skipped', 'text' => 'no check ran', 'notes' => [$m[1]], 'fails' => [], 'n' => [0, 0, 0]];
    }
    $n = preg_match('/^(?:OK|FAILED): (\d+) passed, (\d+) failed, (\d+) skipped$/m', $out, $m) === 1
        ? [(int) $m[1], max((int) $m[2], count($fails)), (int) $m[3]] : null;
    if ($n === null) {
        $fails[] = ($time >= SUITE_TIMEOUT ? 'stopped after ' . SUITE_TIMEOUT . ' s' : "no summary, exit code $code") . '; last output: '
            . trim((string) preg_replace('/\s+/', ' ', substr($out, -300)));
        $n = [0, count($fails), 0];
    } elseif ($code !== 0 && $fails === []) {
        $fails[] = "exit code $code";
        $n[1]    = 1;
    }
    return ['state' => $fails === [] ? 'ok' : 'FAILED', 'text' => "$n[0] passed" . ($n[1] > 0 ? ", $n[1] failed" : '') . ($n[2] > 0 ? ", $n[2] skipped" : ''),
            'notes' => $k[1], 'fails' => $fails, 'n' => $n];
}

/* ---------------------------------------------------------------- scratch database */

final class ScratchDb
{
    /** @var array<string,string> account in the SQL files => scratch account */
    private array $users = [];

    private function __construct(
        public readonly PDO $admin,
        public readonly string $name,
        public readonly string $server,
        public readonly string $password,
        public readonly string $host,
    ) {}

    /** A new database with sql/panel_schema.sql ($schema = false: empty). */
    public static function create(bool $schema = true): self
    {
        $dsn     = (string) getenv('MP_TEST_DB_DSN');
        $host    = (string) getenv('MP_TEST_DB_ACCOUNT_HOST') ?: 'localhost';
        $require = getenv('MP_TEST_REQUIRE_DB') === '1';
        if (preg_match('/^[A-Za-z0-9.%_:-]{1,255}$/D', $host) !== 1) {
            throw new RuntimeException('MP_TEST_DB_ACCOUNT_HOST: not a host name, address or pattern');
        }
        try {
            if ($dsn === '') {
                throw new RuntimeException('MP_TEST_DB_DSN is not set');
            }
            $admin = new PDO($dsn, (string) getenv('MP_TEST_DB_USER') ?: 'root', (string) getenv('MP_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (Throwable $e) {
            $why = 'no access to the test database (' . $e->getMessage() . '): set MP_TEST_DB_DSN, MP_TEST_DB_USER, MP_TEST_DB_PASS';
            if ($require) {
                ok(false, $why);
                finish();
            }
            skipSuite($why);
        }
        $db = new self($admin, 'mp_test_' . suffix(), $dsn, bin2hex(random_bytes(12)), $host);
        atExit(static fn() => self::drop($admin, suffix()));
        $admin->exec("CREATE DATABASE `$db->name` CHARACTER SET utf8mb4");
        $admin->exec("USE `$db->name`");
        if ($schema) {
            $db->run(repoFile('sql/panel_schema.sql'));
        }
        return $db;
    }

    /** Also for run.php, after a suite that had to be killed. */
    public static function drop(PDO $admin, string $suffix): void
    {
        $admin->exec("DROP DATABASE IF EXISTS `mp_test_$suffix`");
        foreach ($admin->query('SELECT User, Host FROM mysql.user WHERE User LIKE ' . $admin->quote('mp\_t\_' . $suffix . '\_%'))->fetchAll(PDO::FETCH_NUM) as [$u, $h]) {
            $admin->exec('DROP USER IF EXISTS ' . $admin->quote($u) . '@' . $admin->quote($h));
        }
    }

    /** SQL with DELIMITER and -- comments, statement by statement. */
    public static function split(string $sql): array
    {
        $out = [];
        $delim = ';';
        $buf = '';
        foreach (preg_split('/\r\n|\r|\n/', $sql) as $line) {
            $t = trim($line);
            if ($buf === '' && ($t === '' || str_starts_with($t, '--') || str_starts_with($t, '#'))) {
                continue;
            }
            if (preg_match('/^DELIMITER\s+(\S+)\s*$/i', $t, $m) === 1) {
                $delim = $m[1];
                continue;
            }
            $buf .= $line . "\n";
            if ($t !== '' && substr($t, -strlen($delim)) === $delim) {
                $stmt = trim(substr(trim($buf), 0, -strlen($delim)));
                if ($stmt !== '') {
                    $out[] = $stmt;
                }
                $buf = '';
            }
        }
        return trim($buf) === '' ? $out : [...$out, trim($buf)];
    }

    /** Runs SQL as the administrator, results of SELECT and CALL read to the end. */
    public function run(string $sql): void
    {
        foreach (self::split($sql) as $stmt) {
            $st = $this->admin->query($stmt);
            while ($st->nextRowset()) {
            }
            $st->closeCursor();
        }
    }

    /** The scratch account that stands for 'mailpanel'@'localhost' (or another account of the SQL files); created once. */
    public function user(string $account): string
    {
        if (!isset($this->users[$account])) {
            $this->users[$account] = 'mp_t_' . suffix() . '_' . $account;
            $this->admin->exec("CREATE USER '{$this->users[$account]}'@'$this->host' IDENTIFIED BY '$this->password'");
        }
        return $this->users[$account];
    }

    /** An SQL file of the repository, with the scratch database and accounts in place of the real ones. */
    public function sql(string $file): string
    {
        $text = (string) preg_replace('/^\s*--.*$/m', '', repoFile('sql/' . $file));
        $text = (string) preg_replace_callback("/'([A-Za-z0-9_]+)'@'localhost'/", fn(array $m): string => "'" . $this->user($m[1]) . "'@'$this->host'", $text);
        return str_replace('mailserver.', "`$this->name`.", $text);
    }

    /** The accounts with exactly the rights of the SQL files. */
    public function grants(string ...$files): void
    {
        foreach ($files === [] ? ['panel_grants.sql'] : $files as $f) {
            $this->run($this->sql($f));
        }
    }

    public function dsn(): string
    {
        return $this->server . ';dbname=' . $this->name . ';charset=utf8mb4';
    }

    /** A connection of a scratch account; $select = false: without a default database. */
    public function connect(string $account = 'mailpanel', bool $select = true): PDO
    {
        return new PDO($select ? $this->dsn() : $this->server, $this->user($account), $this->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /** The .env of the application on this database. */
    public function env(array $more = []): array
    {
        return $more + ['APP_ENV' => 'dev', 'APP_TIMEZONE' => 'UTC', 'PANEL_DB_DSN' => $this->dsn(),
                        'PANEL_DB_USER' => $this->user('mailpanel'), 'PANEL_DB_PASS' => $this->password];
    }

    public function row(string $sql, array $params = []): array
    {
        $s = $this->admin->prepare($sql);
        $s->execute($params);
        return $s->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function value(string $sql, array $params = []): mixed
    {
        $s = $this->admin->prepare($sql);
        $s->execute($params);
        $v = $s->fetchColumn();
        return $v === false ? null : $v;
    }

    /** A fingerprint of every table: equal before and after = nothing was written. */
    public function fingerprint(): array
    {
        $tables = $this->column("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY 1");
        return $this->admin->query('CHECKSUM TABLE ' . implode(', ', array_map(static fn(string $t): string => "`$t`", $tables)))->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function count(string $sql, array $params = []): int
    {
        return (int) $this->value($sql, $params);
    }

    public function column(string $sql, array $params = []): array
    {
        $s = $this->admin->prepare($sql);
        $s->execute($params);
        return $s->fetchAll(PDO::FETCH_COLUMN);
    }

    public function exec(string $sql, array $params = []): void
    {
        $this->admin->prepare($sql)->execute($params);
    }

    /** Settings straight in the table, past the application's cache. */
    public function set(array $settings): void
    {
        foreach ($settings as $k => $v) {
            $this->exec('REPLACE INTO app_settings (k, v) VALUES (?, ?)', [$k, (string) $v]);
        }
        if (class_exists(App\Settings\Settings::class, false)) {
            App\Settings\Settings::flush();
        }
    }

    public function setting(string $k): ?string
    {
        return $this->value('SELECT v FROM app_settings WHERE k = ?', [$k]);
    }

    public function domain(string $name): int
    {
        $id = $this->value('SELECT id FROM virtual_domains WHERE name = ?', [$name]);
        if ($id === null) {
            $this->exec('INSERT INTO virtual_domains (name) VALUES (?)', [$name]);
            $id = $this->admin->lastInsertId();
        }
        return (int) $id;
    }

    /** A mailbox; $password = null: a hash nobody can sign in with. */
    public function mailbox(string $email, ?string $password = null, int $quota = 50, ?int $sendLimit = null): int
    {
        $this->exec('INSERT INTO virtual_users (domain_id, password, email, quota_mb, daily_send_limit) VALUES (?, ?, ?, ?, ?)',
            [$this->domain(substr((string) strrchr($email, '@'), 1)), $password === null ? 'x' : cryptHash($password), $email, $quota, $sendLimit]);
        return (int) $this->admin->lastInsertId();
    }

    public function alias(string $source, string $destination): int
    {
        $this->exec('INSERT INTO virtual_aliases (domain_id, source, destination) VALUES (?, ?, ?)',
            [$this->domain(substr((string) strrchr($source, '@'), 1)), $source, $destination]);
        return (int) $this->admin->lastInsertId();
    }

    public function administrator(string $email, string $password): int
    {
        $this->exec('INSERT INTO panel_admins (email, pwd_hash, created_at) VALUES (?, ?, NOW())', [$email, adminHash($password)]);
        return (int) $this->admin->lastInsertId();
    }

    /** Checks that the account of $pdo may not run $sql. */
    public function denied(PDO $pdo, string $sql, string $label): void
    {
        try {
            $pdo->exec($sql);
            ok(false, "$label: powinno być ODMOWIONE");
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            ok(in_array($code, [1142, 1143, 1044, 1370, 1227], true), "$label: odmowa (kod $code)");
        }
    }
}

function cryptHash(string $password): string
{
    return crypt($password, '$6$' . bin2hex(random_bytes(6)) . '$');
}

/** Argon2id with the smallest cost: the application reads the cost from the hash. */
function adminHash(string $password): string
{
    static $done = [];
    return $done[$password] ??= password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
}

/* ---------------------------------------------------------------- test server and its client */

/** One "browser": its own cookies and CSRF token. */
final class Client
{
    private CurlHandle $h;
    public string $csrf = '';
    /** @var array<string,string> */
    public array $cookies = [];
    /** The name the browser asks for; '' = the address of the test server. */
    public string $host = '';

    public function __construct(private string $base, public string $ip = '')
    {
        $this->h = curl_init();
        curl_setopt_array($this->h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
                                     CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '']);
    }

    /**
     * $post: fields, or fields with a CURLStringFile for a multipart form; $ip in the constructor = the client's address.
     *
     * @return array{code:int,headers:string,body:string,json:?array,cookies:array<string,string>} cookies: name => Set-Cookie line
     */
    public function req(string $method, string $path, array $post = [], array $headers = []): array
    {
        $files = array_filter($post, 'is_object') !== [];
        if ($this->ip !== '') {
            $headers[] = 'X-Test-Ip: ' . $this->ip;
        }
        if ($this->host !== '') {
            $headers[] = 'Host: ' . $this->host;
        }
        if ($this->cookies !== [] && preg_grep('/^Cookie:/i', $headers) === []) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(static fn($k, $v): string => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        curl_setopt($this->h, CURLOPT_URL, $this->base . $path);
        if ($method === 'POST') {
            curl_setopt($this->h, CURLOPT_POSTFIELDS, $files ? $post : http_build_query($post));
        } else {
            curl_setopt($this->h, CURLOPT_HTTPGET, true);
        }
        curl_setopt($this->h, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($this->h, CURLOPT_HTTPHEADER, $headers);
        $raw  = curl_exec($this->h);
        if ($raw === false) {
            throw new RuntimeException("$method $path: " . curl_error($this->h));
        }
        $size = (int) curl_getinfo($this->h, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $size);
        $body = substr($raw, $size);
        $set  = [];
        if (preg_match_all('/^Set-Cookie:\s*([^=;\s]+)=([^;\r\n]*)([^\r\n]*)/mi', $head, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as [$line, $name, $value]) {
                $set[$name] = trim($line);
                if ($value === '' || $value === 'deleted') {
                    unset($this->cookies[$name]);
                } else {
                    $this->cookies[$name] = $value;
                }
            }
        }
        if (preg_match('~(?:Warning|Notice|Deprecated|Fatal error|Parse error)(?:<\\\\?/b>)?: .{1,300}? in .{1,300}? on line ~s', $body, $m) === 1) {
            phpError($method . ' ' . strtok($path, '?') . ' prints: ' . trim(strip_tags($m[0])));
        }
        $json = json_decode($body, true);
        return ['code' => (int) curl_getinfo($this->h, CURLINFO_RESPONSE_CODE), 'headers' => $head, 'body' => $body,
                'json' => is_array($json) ? $json : null, 'cookies' => $set];
    }

    /** One header of an answer, null when it is not there. */
    public static function header(array $answer, string $name): ?string
    {
        return preg_match('/^' . preg_quote($name, '/') . ':\s*(.*?)\s*$/mi', $answer['headers'], $m) === 1 ? $m[1] : null;
    }

    /** A read endpoint, as the panel's JavaScript asks for it. */
    public function get(string $path): array
    {
        return $this->req('GET', $path, [], ['X-Requested-With: fetch']);
    }

    /** A page; keeps its CSRF token for the next forms. */
    public function page(string $path): array
    {
        $r = $this->req('GET', $path);
        if (preg_match('/data-csrf="([0-9a-f]{64})"/', $r['body'], $m) === 1) {
            $this->csrf = $m[1];
        }
        return $r;
    }

    public function portal(string $action, array $post = []): array
    {
        return $this->req('POST', '/portal.php', $post + ['ajax_action' => $action, '_csrf' => $this->csrf], ['X-Requested-With: fetch'])['json'] ?? [];
    }

    public function panel(array $post, bool $csrf = true): array
    {
        return $this->req('POST', '/panel/index.php', $post + ($csrf ? ['_csrf' => $this->csrf] : []) + ['_ajax' => '1'], ['X-Requested-With: fetch']);
    }

    public function upload(array $post, string $field, string $filename, string $content): array
    {
        return $this->panel($post + [$field => new CURLStringFile($content, $filename, 'application/json')]);
    }

    /** Address and password on the portal; returns the answer to the password. */
    public function signIn(string $email, string $password): array
    {
        $this->page('/portal.php');
        $this->portal('check_identity', ['email' => $email]);
        return $this->portal('perform_login', ['password' => $password]);
    }

    /** The PHP session of this browser: reads it, or changes it with the keys of $change (null removes a key). */
    public function session(?array $change = null): array
    {
        $file = tmpDir('sessions') . '/sess_' . ($this->cookies['mailpanel_sess'] ?? '');
        $data = is_file($file) ? (array) unserialize((string) file_get_contents($file), ['allowed_classes' => false]) : [];
        if ($change !== null) {
            $data = array_filter(array_merge($data, $change), static fn($v): bool => $v !== null);
            file_put_contents($file, serialize($data));
        }
        return $data;
    }
}

final class TestServer
{
    /** Runs first in every request: the client's address from X-Test-Ip, and the rewrite rule of assets/panel/.htaccess. */
    private const ROUTER = <<<'PHP'
<?php
if (isset($_SERVER['HTTP_X_TEST_IP'])) {
    $_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_X_TEST_IP'];
}
if (preg_match('~^/assets/panel/v-[0-9a-f]{8}/([a-z-]+\.js)$~', (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m) === 1
    && is_file($_SERVER['DOCUMENT_ROOT'] . '/assets/panel/' . $m[1])) {
    header('Content-Type: text/javascript; charset=utf-8');
    readfile($_SERVER['DOCUMENT_ROOT'] . '/assets/panel/' . $m[1]);
    return true;
}

PHP;

    /** @var resource */
    private $proc;

    private function __construct(public readonly string $url, public readonly ScratchDb $db, private string $log) {}

    /**
     * The real entry points on PHP's built-in server. $env: more lines of .env; $docroot: a copy of the project instead
     * of the repository; $prepend: PHP code run in every request, before the page.
     */
    public static function start(ScratchDb $db, array $env = [], string $docroot = ROOT, string $prepend = ''): self
    {
        if (!function_exists('curl_init')) {
            if (getenv('MP_TEST_REQUIRE_DB') === '1') {
                ok(false, 'the PHP curl extension is missing');
                finish();
            }
            skipSuite('the PHP curl extension is missing');
        }
        static $n = 0;
        $n++;
        $dir = tmpDir("server$n");
        $envFile = appEnv($db->env($env), "server$n.env");
        putFile("$dir/router.php", self::ROUTER . $prepend . "\nreturn false;\n");
        for ($try = 0; $try < 20; $try++) {
            $port = freePort();
            $p = proc_open(phpCmd('-S', "127.0.0.1:$port", '-t', $docroot, "$dir/router.php"),
                [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', "$dir/server.log", 'a'], ['file', "$dir/server.log", 'a']],
                $pipes, $docroot, envWith(['MAILPANEL_ENV_FILE' => $envFile]));
            for ($i = 0; $i < 100 && is_resource($p) && proc_get_status($p)['running']; $i++) {
                $fp = @fsockopen('127.0.0.1', $port, $no, $err, 0.2);
                if ($fp !== false) {
                    fclose($fp);
                    $s = new self("http://127.0.0.1:$port", $db, "$dir/server.log");
                    $s->proc = $p;
                    putFile("$dir/server.pid", (string) proc_get_status($p)['pid']);
                    atExit($s->stop(...));
                    return $s;
                }
                usleep(50000);
            }
        }
        throw new RuntimeException('the test server did not start: ' . file_get_contents("$dir/server.log"));
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            proc_close($this->proc);
        }
    }

    /** What the server wrote to its output since byte $from. */
    public function log(int $from = 0): string
    {
        return substr((string) file_get_contents($this->log), $from);
    }

    public function client(string $ip = ''): Client
    {
        return new Client($this->url, $ip);
    }

    /** @return array{0:Client,1:array} the browser and the answer to the password */
    public function login(string $email, string $password, string $ip = ''): array
    {
        $c = $this->client($ip);
        return [$c, $c->signIn($email, $password)];
    }

    /** A browser signed in to the panel, with the panel's CSRF token. The administrator must not have a mailbox. */
    public function admin(string $email = Demo::ADMIN, string $password = Demo::ADMIN_PASSWORD, string $ip = ''): Client
    {
        [$c, $r] = $this->login($email, $password, $ip);
        if (($r['redirect'] ?? '') !== 'panel/index.php') {
            throw new RuntimeException("$email did not get into the panel: " . json_encode($r, JSON_UNESCAPED_UNICODE));
        }
        $c->page('/panel/index.php');
        return $c;
    }
}

/** The accounts of the HTTP suites and of run.php --serve. */
final class Demo
{
    public const ADMIN            = 'solo@example.test';
    public const ADMIN_PASSWORD   = 'Admin-Pass-12345!';
    public const MAILBOX_PASSWORD = 'DevTest123!';

    /** 29 mailboxes, four administrators, one alias; Polish as the stored default language. */
    public static function fill(ScratchDb $db): void
    {
        $db->mailbox('jan@example.test', self::MAILBOX_PASSWORD, 100);
        $db->mailbox('boss@example.test', self::ADMIN_PASSWORD, 100);
        $db->mailbox('chef@example.test', self::MAILBOX_PASSWORD, 100);
        $prefixed = $db->mailbox('prefixed@example.test', self::ADMIN_PASSWORD, 100);
        $db->exec("UPDATE virtual_users SET password = CONCAT('{SHA512-CRYPT}', password) WHERE id = ?", [$prefixed]);
        $hash = cryptHash(self::MAILBOX_PASSWORD);
        $rows = [];
        foreach (range(1, 25) as $i) {
            array_push($rows, $db->domain('example.test'), $hash, sprintf('user%02d@example.test', $i));
        }
        $db->exec('INSERT INTO virtual_users (domain_id, password, email, quota_mb) VALUES ' . implode(', ', array_fill(0, 25, '(?, ?, ?, 100)')), $rows);
        foreach (['boss@example.test', 'chef@example.test', self::ADMIN, 'prefixed@example.test'] as $a) {
            $db->administrator($a, self::ADMIN_PASSWORD);
        }
        $db->alias('postmaster@example.test', 'jan@example.test');
        $db->set(['admin_lock_threshold' => '50', 'registration_mode' => 'open', 'registration_domains' => 'example.test', 'default_language' => 'pl']);
    }

    /** A scratch database with these accounts and the server on it. */
    public static function serve(array $env = [], string $docroot = ROOT, string $prepend = ''): TestServer
    {
        $db = ScratchDb::create();
        $db->grants();
        self::fill($db);
        return TestServer::start($db, $env + ['LANG_DATA_DIR' => tmpDir('lang')], $docroot, $prepend);
    }
}
