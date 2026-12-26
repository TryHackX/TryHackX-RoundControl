<?php
declare(strict_types=1);

namespace App\Portal;

use App\Admin\AdminRepository;
use App\Admin\Notifications;
use App\Auth\AdminAuthenticator;
use App\Auth\AuthenticatorFactory;
use App\Auth\AuthFlow;
use App\Auth\LoginResult;
use App\I18n\Lang;
use App\Security\Captcha;
use App\Security\Csrf;
use App\Security\Password;
use App\Security\RateLimiter;
use App\Settings\Settings;
use App\Support\AuthLog;
use App\Support\Cookie;
use App\Support\Database;
use App\Support\Env;
use App\Support\Http;
use App\Support\Ip;
use App\Support\Session;
use App\Support\Urls;
use App\Users\Accounts;
use App\Users\NamePolicy;
use App\Users\Registration;
use App\Users\UserRepository;
use PDO;
use Throwable;

use function App\I18n\t;

final class PortalController
{
    private PDO $pdo;
    private UserRepository $users;
    private AdminRepository $admins;
    private RateLimiter $limiter;
    private AuthFlow $flow;

    public function __construct()
    {
        $this->pdo     = Database::pdo();
        $this->users   = new UserRepository($this->pdo);
        $this->admins  = new AdminRepository($this->pdo);
        $this->limiter = new RateLimiter($this->pdo);
        $this->flow    = new AuthFlow();
    }

    /** @return array<string,mixed> */
    public function handle(string $action): array
    {
        $resp = ['ok' => false, 'msg' => '', 'html' => '', 'redirect' => '', 'focus_id' => ''];

        if (!Csrf::check(Http::post('_csrf'))) {
            return ['ok' => false, 'msg' => t('portal.err.csrf'), 'csrf' => Csrf::token()];
        }

        try {
            if (!Ip::isTrusted(Ip::raw()) && $this->limiter->ipBlockedUntil(Ip::bin()) !== null) {
                if ($action === 'register' && $this->limiter->allow('probe', Ip::bin())) {
                    $email = Accounts::normalize((string) Http::post('local', '') . '@' . (string) Http::post('domain', ''));
                    $this->registration()->log(mb_substr($email, 0, 190), 'blocked', 'blocked');
                }
                throw new PortalException(t('rate.ip_blocked'));
            }

            $resp = match ($action) {
                'check_identity'     => $this->checkIdentity($resp),
                'perform_login'      => $this->performLogin($resp),
                'choose_target'      => $this->chooseTarget($resp),
                'verify_code'        => $this->verifyCode($resp),
                'cancel_login'       => $this->cancelLogin($resp),
                'check_availability' => $this->checkAvailability($resp),
                'register'           => $this->register($resp),
                default              => throw new PortalException(t('portal.err.unknown_action')),
            };
        } catch (PortalException $e) {
            $resp['ok']  = false;
            $resp['msg'] = $e->getMessage();
            if ($e->reset) {
                $resp['reset'] = true;
            }
        } catch (Throwable $e) {
            error_log(sprintf(
                'portal: unexpected exception in action "%s": [%s] %s in %s:%d',
                $action, $e::class, $e->getMessage(), $e->getFile(), $e->getLine()
            ));
            $resp['ok']  = false;
            $resp['msg'] = Env::isDev() ? t('portal.err.dev', ['error' => $e->getMessage()]) : t('portal.err.server');
        }

        return $resp;
    }

    private function registration(): Registration
    {
        return new Registration($this->pdo, $this->users);
    }

    private function captchaFailed(string $action): bool
    {
        if (!Captcha::active()) {
            return false;
        }
        if (Captcha::tokenFrom($_POST) !== '' && !$this->limiter->allow('captcha', Ip::bin())) {
            throw new PortalException(t('portal.reg.too_fast'));
        }
        return !Captcha::check($action);
    }

    private function captchaText(): string
    {
        return t(Captcha::providerOf(Captcha::config()) === 'recaptcha_v3' ? 'portal.err.captcha_v3' : 'portal.err.captcha');
    }

    private function checkIdentity(array $resp): array
    {
        $email = Accounts::normalize((string) Http::post('email', ''));
        if ($email === '') {
            throw new PortalException(t('portal.err.email_required'));
        }
        if (!str_contains($email, '@')) {
            $domains = $this->users->domains();
            if (count($domains) === 1 && Accounts::validLocal($email)) {
                $email .= '@' . $domains[0];
            }
        }
        if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new PortalException(t('portal.err.email_format'));
        }
        $blocked = $this->limiter->loginBlocked($email, Ip::bin());
        if ($blocked !== null) {
            throw new PortalException($blocked);
        }
        if (!Ip::isTrusted(Ip::raw()) && $this->captchaFailed('login')) {
            throw new PortalException($this->captchaText());
        }

        $this->flow->start($email);

        $resp['html']     = Screens::password($email, Texts::forgot());
        $resp['focus_id'] = 'inpPassword';
        $resp['email']    = $email;
        $resp['ok']       = true;

        return $resp;
    }

    private function preferredTarget(): string
    {
        return ($_COOKIE['mp_target'] ?? '') === 'webmail' ? 'webmail' : 'admin';
    }

    private function rememberTarget(string $target): void
    {
        Cookie::set('mp_target', $target, 86400 * 180);
    }

    private function performLogin(array $resp): array
    {
        if (!$this->flow->valid('password')) {
            throw PortalException::withReset(t('portal.err.flow_expired'));
        }
        $email = $this->flow->email();
        $shown = Accounts::normalize((string) Http::post('username', ''));
        if ($shown !== '' && $shown !== $email) {
            $this->flow->clear();
            throw PortalException::withReset(t('portal.err.flow_expired'));
        }
        $password = (string) Http::post('password', '');
        if ($password === '') {
            throw new PortalException(t('portal.err.password_required'));
        }
        if (!$this->limiter->takeSlot(Ip::bin())) {
            throw new PortalException(t('portal.err.busy'));
        }
        try {
            return $this->checkPassword($resp, $email, $password);
        } finally {
            $this->limiter->freeSlot();
        }
    }

    private function checkPassword(array $resp, string $email, string $password): array
    {
        $ipBin   = Ip::bin();
        $kind    = $this->admins->findByEmail($email) !== null ? 'admin' : 'webmail';
        $attempt = $this->limiter->begin($kind, $email, $ipBin);
        if ($attempt['blocked'] !== null) {
            $this->flow->clear();
            throw PortalException::withReset($attempt['blocked']);
        }
        if (strlen($password) > 4 * Password::MAX_LENGTH) {
            $this->refused($kind, $email);
        }

        $admin = (new AdminAuthenticator($this->admins))->verify($email, $password);
        if ($admin !== null) {
            $this->limiter->forget($attempt['id']);
            return $this->adminPasswordOk($resp, $email, $password, $admin);
        }

        if (Urls::onPanelHost()) {
            $this->refused($kind, $email);
        }

        $this->flow->clear();
        $result = AuthenticatorFactory::make($this->users)->authenticate($email, $password);
        if ($result === LoginResult::BadCredentials) {
            $this->refused($kind, $email);
        }
        $this->limiter->forget($attempt['id']);
        $this->requireWebmail($result);

        return $this->webmailEntered($resp, $email);
    }

    private function refused(string $kind, string $email): never
    {
        $this->flow->clear();
        AuthLog::failure($kind, $email);
        if ($kind === 'admin') {
            $this->admins->logAttempt($email, false, 'bad_password', Ip::bin());
        }
        throw PortalException::withReset(t('portal.err.bad_credentials'));
    }

    private function requireWebmail(LoginResult $result): void
    {
        if ($result === LoginResult::Unavailable) {
            error_log('portal: the mail server did not answer during a sign-in');
            throw PortalException::withReset(t('portal.err.mail_down'));
        }
        if ($result === LoginResult::Locked) {
            throw PortalException::withReset(t('portal.err.webmail_locked'));
        }
        if ($result !== LoginResult::Ok) {
            throw PortalException::withReset(t('portal.err.webmail_refused'));
        }
    }

    /** @param array{id:int,pwd_hash:string} $admin */
    private function adminPasswordOk(array $resp, string $email, string $password, array $admin): array
    {
        if (Urls::onPanelHost() || !$this->users->exists($email)) {
            return $this->openPanel($resp, $email, $admin);
        }
        $same      = $this->users->passwordMatches($email, $password);
        $preferred = $this->preferredTarget();
        $key       = $this->flow->offerChoice($admin['id'], $admin['pwd_hash'], $same === false ? null : $password);
        $webmail   = $key !== '';

        $resp['ok']         = true;
        $resp['html']       = Screens::choice($email, $preferred, $webmail, in_array($_COOKIE['mp_target'] ?? '', ['admin', 'webmail'], true));
        $resp['focus_id']   = Screens::choiceFocus($preferred, $webmail);
        $resp['choice_key'] = $key;
        $resp['step']       = 'choose';

        return $resp;
    }

    /** @return array{id:int,pwd_hash:string} */
    private function flowAdmin(): array
    {
        $row = $this->admins->findById($this->flow->adminId());
        if ($row === null || !hash_equals($this->flow->adminFp(), hash('sha256', (string) $row['pwd_hash']))) {
            $this->flow->clear();
            throw PortalException::withReset(t('portal.err.choice_expired'));
        }
        return ['id' => (int) $row['id'], 'pwd_hash' => (string) $row['pwd_hash']];
    }

    private function chooseTarget(array $resp): array
    {
        if (!$this->flow->valid('choose')) {
            $this->flow->clear();
            throw PortalException::withReset(t('portal.err.choice_expired'));
        }
        $email = $this->flow->email();

        if (Http::post('target') !== 'webmail') {
            return $this->openPanel($resp, $email, $this->flowAdmin());
        }

        $password = $this->flow->takePassword((string) Http::post('key', ''));
        $this->flow->clear();
        if ($password === null) {
            throw PortalException::withReset(t('portal.err.choice_expired'));
        }
        $this->requireWebmail(AuthenticatorFactory::make($this->users)->authenticate($email, $password));
        return $this->webmailEntered($resp, $email);
    }

    public function enter(string $token): ?string
    {
        if (!Ip::isTrusted(Ip::raw()) && $this->limiter->ipBlockedUntil(Ip::bin()) !== null) {
            return null;
        }
        $admin = $this->admins->takeEntry($token);
        if ($admin === null) {
            return null;
        }
        $this->flow->start($admin['email']);
        return $this->openPanel([], $admin['email'], $admin)['redirect'] ?? 'portal.php';
    }

    /** @param array{id:int,pwd_hash:string} $admin */
    private function openPanel(array $resp, string $email, array $admin): array
    {
        if (Urls::panelElsewhere()) {
            $this->flow->clear();
            $this->rememberTarget('admin');
            $resp['ok']       = true;
            $resp['redirect'] = Urls::panel() . '/portal.php?enter=' . $this->admins->issueEntry($admin['id']);
            return $resp;
        }
        if (!$this->admins->hasCode($admin['id'])) {
            return $this->panelEntered($resp, $email, $admin);
        }
        $this->flow->askCode($admin['id'], $admin['pwd_hash']);

        $resp['ok']       = true;
        $resp['html']     = Screens::code($email);
        $resp['focus_id'] = 'inpCode';
        $resp['step']     = 'code';

        return $resp;
    }

    private function verifyCode(array $resp): array
    {
        if (!$this->flow->valid('code')) {
            $this->flow->clear();
            throw PortalException::withReset(t('portal.err.choice_expired'));
        }
        $email = $this->flow->email();
        $admin = $this->flowAdmin();
        $code  = (string) Http::post('code', '');
        if (trim($code) === '') {
            throw new PortalException(t('portal.err.code_required'));
        }
        $attempt = $this->limiter->begin('totp', $email, Ip::bin());
        if ($attempt['blocked'] !== null) {
            $this->flow->clear();
            throw PortalException::withReset($attempt['blocked']);
        }
        $kind = $this->admins->useCode($admin['id'], $code);
        if ($kind === null) {
            AuthLog::failure('admin', $email);
            $this->admins->logAttempt($email, false, 'bad_code', Ip::bin());
            throw new PortalException(t('portal.err.bad_code'));
        }
        $this->limiter->forget($attempt['id']);
        if ($kind === 'backup') {
            $_SESSION['flash_success'] = t('msg.totp.backup_used', ['left' => $this->admins->backupCodesLeft($admin['id'])]);
        }
        return $this->panelEntered($resp, $email, $admin);
    }

    private function cancelLogin(array $resp): array
    {
        $this->flow->clear();
        $resp['ok'] = true;
        return $resp;
    }

    /** @param array{id:int,pwd_hash:string} $admin */
    private function panelEntered(array $resp, string $email, array $admin): array
    {
        $known = $this->admins->knownNetwork($email, Ip::bin(), 90);
        $this->admins->logAttempt($email, true, 'signed_in', Ip::bin());
        $this->admins->markLogin($admin['id']);
        if (!$known) {
            Notifications::panelLogin($email, Ip::raw());
        }

        Session::regenerate();
        Csrf::rotate();
        $_SESSION['admin_id']       = $admin['id'];
        $_SESSION['admin_username'] = $email;
        $_SESSION['admin_login_at'] = time();
        $_SESSION['admin_fp']       = hash('sha256', $admin['pwd_hash']);
        $this->flow->clear();
        $this->rememberTarget('admin');

        $resp['ok']       = true;
        $resp['redirect'] = 'panel/index.php';

        return $resp;
    }

    private function webmailEntered(array $resp, string $email): array
    {
        try {
            $this->pdo->prepare('CALL sp_register_login(?, ?)')->execute([$email, Ip::raw()]);
        } catch (Throwable $e) {
            error_log('mailpanel: the sign-in history was not written: ' . $e->getMessage());
        }
        $this->rememberTarget('webmail');

        $resp['ok']       = true;
        $resp['redirect'] = './?_task=mail';

        return $resp;
    }

    /** @return array{0:string,1:string} */
    private function parseName(): array
    {
        $local   = Accounts::normalize((string) Http::post('local', ''));
        $domain  = Accounts::normalize((string) Http::post('domain', ''));
        $problem = Accounts::addressProblem($local, $domain, $this->users->registrationDomains());
        if ($problem !== null) {
            throw new PortalException(t('portal.reg.' . $problem));
        }
        return [$local, $domain];
    }

    private function requireOpenRegistration(): void
    {
        if (!$this->registration()->open()) {
            throw new PortalException(t('portal.reg.disabled'));
        }
        if (!$this->limiter->allow('probe', Ip::bin())) {
            throw new PortalException(t('portal.reg.too_fast'));
        }
    }

    private function checkAvailability(array $resp): array
    {
        $this->requireOpenRegistration();
        [$local, $domain] = $this->parseName();
        $why = (new NamePolicy($this->pdo))->check($local, $local . '@' . $domain);

        $resp['ok']     = true;
        $resp['status'] = $why === [] ? 'free' : 'taken';
        $resp['msg']    = match (true) {
            $why === []                                                 => t('portal.reg.free'),
            isset($why['reserved_base']) || isset($why['reserved_list']) => t('portal.reg.reserved'),
            isset($why['taken'])                                        => t('portal.reg.taken'),
            default                                                     => t('portal.reg.unavailable'),
        };

        return $resp;
    }

    private function register(array $resp): array
    {
        $this->requireOpenRegistration();
        [$local, $domain] = $this->parseName();
        $email = $local . '@' . $domain;
        $pass  = (string) Http::post('password', '');

        if ($pass !== (string) Http::post('password2', '')) {
            throw new PortalException(t('portal.reg.pass_mismatch'));
        }
        $problem = Password::problem($pass, $email);
        if ($problem !== null) {
            throw new PortalException(Password::problemText($problem));
        }
        if (Accounts::isReserved($local, Settings::get('reserved_local_parts'))) {
            throw new PortalException(t('portal.reg.reserved_name'));
        }
        if (Texts::rules() !== '' && Http::post('rules') !== '1') {
            throw new PortalException(t('portal.reg.rules_required'));
        }
        if ($this->captchaFailed('register')) {
            throw new PortalException($this->captchaText());
        }
        if (!$this->limiter->lockRegistration()) {
            throw new PortalException(t('portal.reg.retry_later'));
        }
        try {
            $throttle = $this->limiter->registrationThrottle(Ip::bin());
            if (!$throttle['ok']) {
                $this->registration()->log($email, 'failed', $throttle['code']);
                throw new PortalException($throttle['msg']);
            }
            $why = (new NamePolicy($this->pdo))->check($local, $email);
            if ($why !== []) {
                throw new PortalException(t(isset($why['taken']) ? 'portal.reg.exists' : 'portal.reg.name_unavailable'));
            }
            $waiting = Settings::text('registration_mode') === 'approval';
            if (!$this->registration()->accept($email, Password::dovecotHash($pass), $waiting, Lang::current())) {
                throw new PortalException(t('portal.reg.exists'));
            }
        } finally {
            $this->limiter->unlockRegistration();
        }
        if ($waiting) {
            Notifications::accountWaiting($email, Ip::raw());
        }

        $resp['ok']      = true;
        $resp['waiting'] = $waiting;
        $resp['msg']     = t($waiting ? 'portal.reg.waiting' : 'portal.reg.created');

        return $resp;
    }
}
