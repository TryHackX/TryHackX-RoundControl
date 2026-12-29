<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

// plugins/custom_auth on a test server, in a copy of the project next to a stand-in for the parts of Roundcube 1.7 it uses.
$db = ScratchDb::create();
$db->grants();
$db->mailbox('jan.kowalski@example.test');
$db->set(['default_language' => 'pl', 'enabled_languages' => 'pl,en', 'pwd_min_length' => '14', 'pwd_require_upper' => '1', 'pwd_require_digit' => '1', 'pwd_require_special' => '1', 'pwd_block_common' => '1']);
$www = copyRepo(tmpDir('webmail'), ['app', 'assets', 'plugins']);
putFile("$www/index.php", <<<'PHP'
<?php
final class Output
{
    public bool $ajax_call = false;
    public function command($name, ...$args) { echo "command $name(", implode(', ', $args), ")\n"; }
    public function send($template = null, $exit = true) { echo "send $template\n"; exit; }
    public function show_message($message, $type = 'notice') { echo "$type: $message\n"; }
}
final class User
{
    public $ID = null;
    public $language = 'pl_PL';
    public function get_username($part = null) { return 'jan.kowalski@example.test'; }
}
final class rcmail
{
    public User $user;
    public Output $output;
    private static ?rcmail $instance = null;
    public static function get_instance($mode = 0, $env = '')
    {
        if (self::$instance === null) {
            self::$instance = new self();
            self::$instance->user = new User();
            self::$instance->output = new Output();
        }
        return self::$instance;
    }
}
final class rcube { public static function raise_error($arg, $log = false, $terminate = false) { echo 'logged: ', $arg['message'], "\n"; } }
final class rcube_utils
{
    public const INPUT_POST = 2;
    public static function get_input_string($name, $source, $allow_html = false, $charset = null) { return $source === self::INPUT_POST ? (string) ($_POST[$name] ?? '') : ''; }
}
abstract class rcube_plugin
{
    public array $hooks = [];
    public function add_hook($hook, $callback) { $this->hooks[$hook] = $callback; }
    abstract public function init();
}
$rcmail = rcmail::get_instance();
$rcmail->user->ID = isset($_GET['user']) ? 7 : null;
$rcmail->user->language = $_GET['language'] ?? 'pl_PL';
$rcmail->output->ajax_call = isset($_GET['ajax']);
require __DIR__ . '/plugins/custom_auth/custom_auth.php';
$plugin = new custom_auth();
$plugin->init();
$args = $plugin->hooks[$_GET['hook'] ?? 'startup'](['task' => 'mail', 'action' => $_GET['action'] ?? '']);
echo 'goes on: ', $args['action'] ?? '', "\n";
PHP);
$site = TestServer::start($db, ['APP_ENV' => 'prod'], $www);
$ask  = static fn(string $query, array $post = []): array => $site->client()->req($post === [] ? 'GET' : 'POST', "/index.php?$query", $post);

group('webmail bez zalogowania');
$r = $ask('');
eq([$r['code'], Client::header($r, 'Location'), $r['body']], [302, '/portal.php?webmail=1', ''], 'a page: to the portal, and an administrator stays on it (webmail=1)');
foreach (['ajax=1' => 'a request of the page', '_framed=1' => 'a frame of the page'] as $query => $what) {
    $r = $ask($query);
    eq([$r['code'], $r['body']], [200, "command session_error(/portal.php?webmail=1)\nsend iframe\n"], "$what: told that the session ended, not sent a sign-in page");
}
foreach (['logout_after' => 'signing out', 'unauthenticated' => 'a session that ended while the page was open'] as $hook => $what) {
    $r = $ask("hook=$hook");
    eq([$r['code'], Client::header($r, 'Location'), $r['body']], [302, '/portal.php?webmail=1', ''], "$what: straight to the portal, never to the sign-in form of Roundcube");
}

group('webmail po zalogowaniu: hasło według zasad panelu');
eq($ask('user=1&action=list')['body'], "goes on: list\n", 'anything else is left alone');
$change = static fn(string $password, string $more = ''): string => $ask("user=1&action=plugin.password-save$more", ['_newpasswd' => $password])['body'];
eq($change('Zielona-Chmura-77!'), "goes on: plugin.password-save\n", 'a good password is saved by the password plugin');
$bad = ['Krotkie-1!' => 'pwd.policy', 'zielona-chmura-77!' => 'pwd.policy', 'Jan.Kowalski-2026!' => 'pwd.contains_name', 'Password-12345!' => 'pwd.too_common', 'Aa1!' . str_repeat('x', 300) => 'pwd.too_long'];
foreach ($bad as $password => $message) {
    $body = $change((string) $password);
    ok(says($body, $message) && str_starts_with($body, 'error: ') && str_ends_with($body, "goes on: plugin.password\n"), substr((string) $password, 0, 24) . ': refused with the reason, the form is shown again');
}
ok(says($change('Krotkie-1!', '&language=en_US'), 'pwd.policy', 'en') && says($change('Krotkie-1!', '&language=de_DE'), 'pwd.policy'), 'in the language of the mailbox; a language the panel does not have: the one of the site');
ok(!str_contains($change('Krotkie-1!'), 'Krotkie-1!'), 'the password itself is never shown');
$down = TestServer::start($db, ['APP_ENV' => 'prod', 'PANEL_DB_DSN' => 'mysql:host=127.0.0.1;port=1;dbname=x'], $www);
$body = $down->client()->req('POST', '/index.php?user=1&action=plugin.password-save', ['_newpasswd' => 'Krotkie-1!'])['body'];
ok(str_starts_with($body, 'logged: custom_auth:') && str_ends_with($body, "goes on: plugin.password-save\n"), 'the panel\'s database is down: the webmail goes on, the reason is logged');

finish();
