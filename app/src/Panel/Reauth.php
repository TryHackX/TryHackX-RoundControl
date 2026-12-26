<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AdminGuard;
use App\Admin\AdminRepository;
use App\Admin\AuditLog;
use App\Admin\Notifications;
use App\I18n\Lang;
use App\Security\Password;
use App\Support\AuthLog;
use App\Support\Ip;

use function App\I18n\t;

final class Reauth
{
    public const LIMIT = 5;
    public const FIELD = 'admin_confirm_password';

    /** @var array{id:int,pwd_hash:string}|null */
    private ?array $confirmed = null;

    public function __construct(
        private AdminRepository $admins,
        private AuditLog $audit,
        private ActionResult $r,
    ) {}

    public function required(string $reason, string $what): bool
    {
        if (!isset($_POST[self::FIELD])) {
            $this->r->reauth = true;
            $this->r->data['reauth_text'] = t('reauth.' . $reason);
            $this->r->error  = isset($_POST['_ajax']) ? '' : t('reauth.needs_js');
            return false;
        }
        if ($this->confirm((string) $_POST[self::FIELD], $what) === null) {
            $this->r->reauth = !$this->r->ended;
            $this->r->data['reauth_text'] = t('reauth.' . $reason);
            return false;
        }
        return true;
    }

    /** @return array{id:int,pwd_hash:string}|null */
    public function confirm(string $password, string $what): ?array
    {
        if ($this->confirmed !== null) {
            return $this->confirmed;
        }
        $this->r->values[self::FIELD] = '';
        $admin = $this->admins->findById(AdminGuard::id());
        if ($admin !== null && $password !== '' && Password::verifyAdmin($password, (string) $admin['pwd_hash'])) {
            $_SESSION['reauth_fail'] = 0;
            return $this->confirmed = ['id' => (int) $admin['id'], 'pwd_hash' => (string) $admin['pwd_hash']];
        }

        $fails = (int) ($_SESSION['reauth_fail'] ?? 0) + 1;
        $_SESSION['reauth_fail'] = $fails;
        $this->audit->log('REAUTH_FAILED', Lang::site('audit.reauth_failed', ['what' => $what, 'n' => $fails, 'max' => self::LIMIT]));
        AuthLog::reauthFailure(AdminGuard::username());
        $this->r->refresh('audit');

        if ($fails >= self::LIMIT) {
            $this->audit->log('REAUTH_LOCKOUT', Lang::site('audit.reauth_lockout', ['max' => self::LIMIT]));
            Notifications::lockout(AdminGuard::username(), Ip::raw());
            $this->r->ended = true;
            $this->r->error = t('msg.reauth.too_many');
        } else {
            $this->r->error = t('msg.reauth.bad_pass_left', ['left' => self::LIMIT - $fails]);
        }
        return null;
    }
}
