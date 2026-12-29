<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

// App\Auth\RoundcubeImapAuthenticator runs in a copy of app/ next to a stand-in for Roundcube: the classes and methods of
// Roundcube 1.7 the class uses, with the behaviour that matters (no session object while another session has an id).
$rc = copyRepo(tmpDir('rc'), ['app']);
putFile("$rc/program/include/iniset.php", <<<'PHP'
<?php
final class Trace
{
    public static array $calls = [];
    public static array $case  = [];
}
class rcube_session
{
    public function remove($var = null) { Trace::$calls[] = "session->remove($var)"; }
    public function regenerate_id($destroy = true) { Trace::$calls[] = 'session->regenerate_id(' . var_export($destroy, true) . ')'; }
    public function set_auth_cookie() { Trace::$calls[] = 'session->set_auth_cookie()'; }
}
class rcube_plugin_api
{
    public function exec_hook($hook, $args = [])
    {
        Trace::$calls[] = "hook $hook";
        if ($hook !== 'authenticate') {
            return $args;
        }
        Trace::$case['asked'] = $args;
        return (Trace::$case['plugin'] ?? []) + $args + ['abort' => false];
    }
}
class rcmail
{
    public const ERROR_STORAGE = -2;
    public const ERROR_INVALID_REQUEST = 1;
    public const ERROR_INVALID_HOST = 2;
    public const ERROR_COOKIES_DISABLED = 3;
    public const ERROR_RATE_LIMIT = 4;
    public ?rcube_session $session = null;
    public rcube_plugin_api $plugins;
    private static ?rcmail $instance = null;
    public static function get_instance($mode = 0, $env = '')
    {
        if (self::$instance === null) {
            Trace::$calls[] = 'get_instance()';
            Trace::$case['portal_session'] = [session_status() === PHP_SESSION_ACTIVE, session_id()];
            self::$instance = new self();
            self::$instance->plugins = new rcube_plugin_api();
            self::$instance->session = session_id() === '' ? new rcube_session() : null;
        }
        return self::$instance;
    }
    public function kill_session()
    {
        Trace::$calls[] = 'kill_session()';
        if (Trace::$case['kill_fails'] ?? false) {
            throw new RuntimeException('session storage is down');
        }
    }
    public function load_language($lang = null, $add = [], $merge = [])
    {
        Trace::$calls[] = "load_language($lang)";
        if (Trace::$case['language_fails'] ?? false) {
            throw new RuntimeException('no such language');
        }
    }
    public function autoselect_host() { return 'ssl://imap.example.test:993'; }
    public function login($username, $password, $host = null, $cookiecheck = false)
    {
        Trace::$calls[] = 'login(' . implode(', ', [$username, $password, $host, var_export($cookiecheck, true)]) . ')';
        return $password === 'Right-1!' && !isset(Trace::$case['login_error']);
    }
    public function login_error() { return Trace::$case['login_error'] ?? null; }
    public function log_login($user = null, $failed_login = false, $error_code = 0) { Trace::$calls[] = 'log_login()'; }
}
PHP);
putFile("$rc/run.php", <<<'PHP'
<?php
[, $password, $case] = $argv;
require __DIR__ . '/app/bootstrap.php';
App\I18n\Lang::force('pl');
session_name('mailpanel_sess');
session_start();
$_SESSION['mark'] = 'portal';
$file = session_save_path() . '/sess_' . session_id();
require __DIR__ . '/program/include/iniset.php';
Trace::$case = json_decode($case, true);
try {
    $r = (new App\Auth\RoundcubeImapAuthenticator())->authenticate('jan@example.test', $password)->name;
} catch (Error $e) {
    $r = $e->getMessage();
}
$_SESSION['mark'] = 'webmail';
echo json_encode(['result' => $r, 'calls' => Trace::$calls, 'case' => Trace::$case, 'session' => unserialize((string) file_get_contents($file))]);
PHP);
putFile("$rc/.env", "APP_ENV=prod\n");

/** One sign-in in a process of its own. */
$signIn = static function (string $password = 'Right-1!', array $case = []) use ($rc): array {
    [$code, $all, $out] = runPhp(["$rc/run.php", $password, json_encode((object) $case)], '', ['MAILPANEL_ENV_FILE' => "$rc/.env"]);
    $r = json_decode($out, true);
    return $code === 0 && is_array($r) ? $r : ['result' => "exit code $code: $all", 'calls' => [], 'case' => [], 'session' => []];
};
$login = 'login(jan@example.test, Right-1!, ssl://imap.example.test:993, true)';
$after = ['session->remove(temp)', 'session->regenerate_id(false)', 'session->set_auth_cookie()', 'log_login()', 'hook login_after'];

group('Roundcube: a successful sign-in, step by step as in its index.php');
$r = $signIn();
eq($r['result'], 'Ok', 'right password: signed in');
eq($r['calls'], ['get_instance()', 'kill_session()', 'load_language(pl)', 'hook authenticate', $login, ...$after], 'the order of the calls');
eq($r['case']['asked'] ?? null, ['host' => 'ssl://imap.example.test:993', 'user' => 'jan@example.test', 'pass' => 'Right-1!', 'valid' => true, 'cookiecheck' => true],
    'plugins see the host, the address, the password and the two flags');

group('Roundcube: the portal\'s own session');
eq($r['case']['portal_session'] ?? null, [false, ''], 'closed and without an id before Roundcube starts (or it would have no session object)');
eq($r['session'], ['mark' => 'portal'], 'written before the hand-over, and nothing goes into it afterwards');

group('Roundcube: refusals');
$r = $signIn('Wrong-1!');
eq($r['result'], 'BadCredentials', 'wrong password');
eq(array_values(array_intersect($r['calls'], $after)), [], '... no new session id, no cookie, no entry in the sign-in log');
foreach (['abort' => ['abort' => true], 'valid' => ['valid' => false]] as $what => $answer) {
    $r = $signIn('Right-1!', ['plugin' => $answer]);
    eq([$r['result'], array_values(preg_grep('/^login\(/', $r['calls']))], ['BadCredentials', []], "a plugin answers \"$what\": refused, Roundcube is not asked to sign in");
}
$r = $signIn('Right-1!', ['plugin' => ['user' => 'jan.nowak@example.test', 'host' => 'other.example.test']]);
ok(in_array('login(jan.nowak@example.test, Right-1!, other.example.test, true)', $r['calls'], true), 'a plugin may change the user and the host');
foreach ([['ERROR_STORAGE', -2, 'Unavailable'], ['ERROR_INVALID_HOST', 2, 'Unavailable'], ['ERROR_RATE_LIMIT', 4, 'Locked'], ['ERROR_INVALID_REQUEST', 1, 'BadCredentials']] as [$name, $error, $expected]) {
    eq($signIn('Right-1!', ['login_error' => $error])['result'], $expected, "$name: $expected");
}

group('Roundcube: trouble that must not stop a sign-in');
$r = $signIn('Right-1!', ['kill_fails' => true]);
ok($r['result'] === 'Ok' && in_array('session->set_auth_cookie()', $r['calls'], true), 'the previous session cannot be destroyed: signed in anyway');
$r = $signIn('Right-1!', ['language_fails' => true]);
ok($r['result'] === 'Ok' && in_array('session->set_auth_cookie()', $r['calls'], true), 'the language cannot be set: signed in anyway');

group('Roundcube: a newer version without one of these methods');
$stub = (string) file_get_contents("$rc/program/include/iniset.php");
foreach (['get_instance', 'autoselect_host', 'login', 'login_error', 'log_login', 'exec_hook', 'remove', 'regenerate_id', 'set_auth_cookie'] as $method) {
    putFile("$rc/program/include/iniset.php", str_replace("function $method(", "function gone_$method(", $stub));
    $r = $signIn($method === 'login_error' ? 'Wrong-1!' : 'Right-1!');
    ok(str_contains((string) $r['result'], 'Call to undefined method') && str_contains((string) $r['result'], "::$method()"), "without $method(): an error that names it, never a silent refusal");
}

finish();
