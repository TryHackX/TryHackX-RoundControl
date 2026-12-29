<?php
declare(strict_types=1);

/** The portal with a mail server that does not answer: the attempt is not a wrong password. */

require __DIR__ . '/lib.php';

$db = ScratchDb::create();
$db->grants();
$db->mailbox('jan@example.test', 'DevTest123!');
$db->set(['default_language' => 'pl', 'registration_mode' => 'closed']);
bootApp($db->env(['APP_ENV' => 'prod']));
$sys = new FakeSystem(tmpDir('system'));
$sys->install();
eval('namespace App\Auth;
    final class AuthenticatorFactory {
        public static LoginResult $next = LoginResult::Ok;
        public static function make($users): ImapAuthenticator {
            return new class(self::$next) implements ImapAuthenticator {
                public function __construct(private LoginResult $r) {}
                public function authenticate(string $email, string $password): LoginResult { return $this->r; }
            };
        }
    }');

group('awaria poczty i blokada w Roundcube to nie złe hasło');
$rows = static fn(): int => $db->count("SELECT COUNT(*) FROM throttle_events WHERE kind = 'webmail'");
$log  = tmpDir() . '/php.log';
$old  = ini_set('error_log', $log);
foreach ([['Unavailable', 'portal.err.mail_down', 0, 0], ['Locked', 'portal.err.webmail_locked', 0, 0], ['BadCredentials', 'portal.err.bad_credentials', 1, 1]] as [$name, $text, $added, $lines]) {
    $before = $rows();
    $sys->calls('syslog');
    portal('check_identity', ['email' => 'jan@example.test'], '203.0.113.9');
    App\Auth\AuthenticatorFactory::$next = constant('App\Auth\LoginResult::' . $name);
    $r = portal('perform_login', ['password' => 'x'], '203.0.113.9');
    ok(empty($r['ok']) && says($r['msg'], $text), "$name: " . ($r['msg'] ?? ''));
    eq([$rows() - $before, count($sys->calls('syslog'))], [$added, $lines], "$name: proby i wpisy dla Fail2Ban");
}
ini_set('error_log', (string) $old);

finish();
