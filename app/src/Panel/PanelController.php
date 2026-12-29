<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AdminRepository;
use App\Admin\AuditLog;
use App\Security\Csrf;
use App\Support\Database;
use App\Support\Env;
use App\Support\Http;
use App\Support\Session;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

use function App\I18n\t;

final class PanelController
{
    public const TABS = ['settings', 'users', 'bans', 'logs', 'fail2ban', 'security'];

    private const ACTIONS = [
        'update_settings'       => ['settings', 'saveSettings'],
        'update_texts'          => ['settings', 'saveTexts'],
        'lang_op'               => ['settings', 'languageOp'],
        'log_retention_save'    => ['settings', 'saveRetention'],
        'log_cleanup_now'       => ['settings', 'cleanupLogsNow'],
        'update_security'       => ['security', 'saveSecurity'],
        'update_password_rules' => ['security', 'savePasswordRules'],
        'update_notifications'  => ['security', 'saveNotifications'],
        'update_panel_entry'    => ['security', 'savePanelEntry'],
        'update_trusted'        => ['security', 'saveTrusted'],
        'update_antispam'       => ['security', 'saveAntispam'],
        'change_password'       => ['security', 'changePassword'],
        'totp_start'            => ['security', 'startCode'],
        'totp_enable'           => ['security', 'enableCode'],
        'totp_disable'          => ['security', 'disableCode'],
        'totp_backup'           => ['security', 'newBackupCodes'],
        'save_fail2ban'         => ['fail2ban', 'saveFail2ban'],
        'update_user_quota'     => ['accounts', 'updateUserQuota'],
        'reset_user_password'   => ['accounts', 'resetUserPassword'],
        'disconnect_user'       => ['accounts', 'disconnectUser'],
        'create_user'           => ['accounts', 'createUser'],
        'delete_user_confirm'   => ['accounts', 'deleteUser'],
        'restore_user'          => ['accounts', 'restoreUser'],
        'decide_pending'        => ['accounts', 'decidePending'],
        'delete_alias'          => ['accounts', 'deleteAlias'],
        'ban_user_ip'           => ['bans', 'banUserIp'],
        'f2b_ban'               => ['bans', 'fail2banBanIp'],
        'move_ban'              => ['bans', 'moveBan'],
        'unban_ip'              => ['bans', 'unbanIp'],
        'scan_ban'              => ['scanner', 'scanBan'],
        'check_now'             => ['health', 'checkNow'],
    ];

    private const READS = [
        'ajax_fetch_users'        => ['accounts', 'ajaxUsers'],
        'ajax_fetch_reg_logs'     => ['logs', 'ajaxLog', 'reg'],
        'ajax_fetch_admin_logs'   => ['logs', 'ajaxLog', 'admin'],
        'ajax_fetch_audit_logs'   => ['logs', 'ajaxLog', 'audit'],
        'ajax_fetch_history_logs' => ['logs', 'ajaxLog', 'history'],
        'ajax_stats'              => ['logs', 'ajaxStats'],
        'ajax_quota_usage'        => ['accounts', 'ajaxQuotaUsage'],
        'ajax_user_ips'           => ['accounts', 'ajaxUserIps'],
        'ajax_connections'        => ['accounts', 'ajaxConnections'],
        'ajax_delete_info'        => ['accounts', 'ajaxDeleteInfo'],
        'ajax_check_user'         => ['accounts', 'ajaxCheckUser'],
        'ajax_sent_today'         => ['accounts', 'ajaxSentToday'],
        'ajax_fetch_deleted'      => ['accounts', 'ajaxDeleted'],
        'ajax_fetch_pending'      => ['accounts', 'ajaxPending'],
        'ajax_fetch_bans'         => ['bans', 'ajaxBans'],
        'ajax_f2b'                => ['bans', 'ajaxOverview'],
        'ajax_scan'               => ['scanner', 'ajaxScan'],
        'ajax_health'             => ['health', 'ajaxHealth'],
    ];

    private ActionResult $r;
    private PageData $page;
    /** @var array<string,object> */
    private array $parts;

    public function __construct(?PDO $pdo = null)
    {
        $pdo ??= Database::pdo();
        $this->r  = new ActionResult();
        $users    = new UserAdminRepository($pdo);
        $logs     = new LogRepository($pdo);
        $admins   = new AdminRepository($pdo);
        $audit    = new AuditLog($pdo);
        $tempBans = new TempBans($pdo);
        $history  = new BanHistory($pdo);
        $reauth   = new Reauth($admins, $audit, $this->r);
        $bans     = new BanActions(new BanRepository($pdo), $tempBans, $history, $audit, $reauth, $this->r);
        $this->parts = [
            'settings' => new SettingsActions($pdo, $users, $audit, $reauth, $this->r),
            'security' => new SecurityActions($admins, $audit, $reauth, $this->r),
            'accounts' => new AccountActions($pdo, $users, $audit, $reauth, $this->r),
            'bans'     => $bans,
            'scanner'  => new ScanActions($pdo, $tempBans, $history, $audit, $reauth, $this->r),
            'fail2ban' => new Fail2banActions($audit, $reauth, $this->r),
            'logs'     => new LogActions($pdo, $logs, $audit),
            'health'   => new HealthActions($audit, $this->r),
        ];
        $this->page = new PageData($pdo, $users, $logs, $admins, $bans);
    }

    public function handle(): void
    {
        if (Http::isPost()) {
            if (!Csrf::check(Http::post('_csrf'))) {
                $this->r->error = t('msg.common.csrf');
                $this->r->csrf  = true;
                $this->respond();
            }
            if ($this->read($_POST)) {
                return;
            }
            if (isset($_POST['log_export'])) {
                $this->parts['logs']->export();
            }
            $this->perform();
            $this->respond();
        }
        if (isset($_GET['ajax_csrf'])) {
            Http::json(['ok' => true, 'csrf' => Csrf::token()]);
        }
        if (isset($_GET['lang_export'])) {
            LanguageAdmin::export((string) $_GET['lang_export']);
        }
        if (!$this->read($_GET)) {
            echo $this->page->html();
        }
    }

    public function perform(): ActionResult
    {
        try {
            foreach (self::ACTIONS as $field => [$part, $method]) {
                if (isset($_POST[$field])) {
                    $this->parts[$part]->$method();
                    return $this->r;
                }
            }
            $this->r->error = t('msg.common.unknown_op');
        } catch (Throwable $e) {
            error_log(sprintf('panel: exception in a POST action: [%s] %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
            $shown = Env::isDev() || ($e instanceof RuntimeException && !$e instanceof PDOException);
            $this->r->success = '';
            $this->r->error   = $shown ? t('msg.common.op_failed_detail', ['detail' => $e->getMessage()]) : t('msg.common.op_failed');
        }
        return $this->r;
    }

    public function page(): PageData
    {
        return $this->page;
    }

    private function respond(): never
    {
        if ($this->r->ended) {
            Session::destroy();
        }
        if (Http::isAjax()) {
            if ($this->r->ended || $this->r->csrf) {
                http_response_code(403);
            }
            Http::json($this->r->json());
        }
        if ($this->r->ended) {
            header('Location: ../portal.php');
            exit;
        }
        foreach (['success', 'error'] as $kind) {
            if ($this->r->$kind !== '') {
                $_SESSION['flash_' . $kind] = $this->r->$kind;
            }
        }
        $tab = (string) ($_POST['_tab'] ?? 'settings');
        header('Location: index.php?tab=' . (in_array($tab, self::TABS, true) ? $tab : 'settings'));
        exit;
    }

    /** @param array<string,mixed> $in */
    private function read(array $in): bool
    {
        foreach (self::READS as $field => $call) {
            if (isset($in[$field])) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                $this->parts[$call[0]]->{$call[1]}(...array_slice($call, 2));
                return true;
            }
        }
        return false;
    }
}
