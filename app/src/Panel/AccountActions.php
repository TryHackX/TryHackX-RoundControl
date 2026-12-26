<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AuditLog;
use App\I18n\Lang;
use App\Security\Password;
use App\Settings\Settings;
use App\Support\Http;
use App\Support\View;
use App\System\Mailboxes;
use App\Users\Accounts;
use App\Users\NamePolicy;
use App\Users\Registration;
use App\Users\UserRepository;
use PDO;
use Throwable;

use function App\I18n\t;

final class AccountActions
{
    private const CA_NAMES = ['admin', 'administrator', 'hostmaster', 'postmaster', 'webmaster'];

    private UserRepository $names;

    public function __construct(
        private PDO $pdo,
        private UserAdminRepository $users,
        private AuditLog $audit,
        private Reauth $reauth,
        private ActionResult $r,
    ) {
        $this->names = new UserRepository($pdo);
    }

    private function postedEmail(string $idField, string $emailField): ?string
    {
        $stored = $this->users->emailById((int) ($_POST[$idField] ?? 0));
        if ($stored === null || Accounts::normalize($stored) !== Accounts::normalize((string) ($_POST[$emailField] ?? ''))) {
            $this->r->error = t('msg.users.gone_mismatch');
            $this->r->refresh('users');
            return null;
        }
        return Accounts::normalize($stored);
    }

    private function postedLimit(string $field): int|false|null
    {
        $limit = SendLimit::parse((string) ($_POST[$field] ?? ''));
        if ($limit === false) {
            $this->r->error = t('msg.common.bad_send_limit', ['max' => SendLimit::MAX]);
        }
        return $limit;
    }

    private function limitAllowed(?int $new, ?int $old, string $email): bool
    {
        $global = Settings::int('daily_send_limit');
        return !SendLimit::looser($new ?? $global, $old ?? $global)
            || $this->reauth->required('send_limit', Lang::site('audit.reauth_what_send_limit') . ' (' . $email . ')');
    }

    public function updateUserQuota(): void
    {
        $id  = (int) ($_POST['user_id'] ?? 0);
        $now = $this->users->limits($id);
        if ($now === null) {
            $this->r->error = t('msg.users.gone_mismatch');
            $this->r->refresh('users');
            return;
        }
        $mb = Quota::parse((string) ($_POST['user_quota_value'] ?? ''), Quota::normalizeUnit($_POST['user_quota_unit'] ?? 'MiB'));
        if (!is_int($mb)) {
            $this->r->error = t('msg.common.bad_quota');
            return;
        }
        $limit = $this->postedLimit('user_send_limit');
        if ($limit === false || !$this->limitAllowed($limit, $now['limit'], $now['email'])) {
            return;
        }
        $this->users->updateLimits($id, $mb, $limit);

        $this->audit->log('USER_QUOTA', Lang::site('audit.user_quota', [
            'email' => $now['email'], 'id' => $id,
            'old_quota' => Quota::display($now['quota']), 'quota' => Quota::display($mb),
            'old_limit' => SendLimit::text($now['limit'], true), 'limit' => SendLimit::text($limit, true),
        ]));
        $this->r->success = t('msg.users.quota_updated', ['email' => $now['email'], 'quota' => Quota::display($mb), 'limit' => SendLimit::text($limit)]);
        $this->r->refresh('users');
        $this->r->data['id'] = $id;
    }

    private function postedPassword(string $first, string $second, string $email): ?string
    {
        $pass = (string) ($_POST[$first] ?? '');
        if ($pass !== (string) ($_POST[$second] ?? '')) {
            $this->r->error = t('msg.common.pass_mismatch');
            return null;
        }
        $problem = Password::problem($pass, $email);
        if ($problem !== null) {
            $this->r->error = Password::problemText($problem);
            return null;
        }
        return $pass;
    }

    public function resetUserPassword(): void
    {
        $id    = (int) ($_POST['user_id'] ?? 0);
        $email = $this->postedEmail('user_id', 'user_email');
        if ($email === null) {
            return;
        }
        $pass = $this->postedPassword('new_password', 'new_password2', $email);
        if ($pass === null) {
            return;
        }
        if ($this->reauth->confirm((string) ($_POST[Reauth::FIELD] ?? ''), Lang::site('audit.reauth_what_reset', ['email' => $email, 'id' => $id])) === null) {
            return;
        }
        $this->users->updatePassword($id, Password::dovecotHash($pass));
        $cut = Mailboxes::disconnect($email);
        $this->audit->log('USER_PASS_RESET', Lang::site('audit.user_pass_reset', ['email' => $email, 'id' => $id]));
        $this->r->success = t('msg.users.pass_reset', ['email' => $email]) . ' ' . t($cut ? 'msg.users.disconnected' : 'msg.users.not_disconnected');
        $this->r->keep    = !$cut;
        $this->r->values  = ['new_password' => '', 'new_password2' => '', Reauth::FIELD => ''];
        $this->r->refresh('audit');
    }

    public function disconnectUser(): void
    {
        $email = $this->postedEmail('user_id', 'user_email');
        if ($email === null) {
            return;
        }
        if (!Mailboxes::disconnect($email)) {
            $this->r->error = t('msg.users.not_disconnected');
            return;
        }
        $this->audit->log('USER_DISCONNECT', Lang::site('audit.user_disconnect', ['email' => $email]));
        $this->r->success = t('msg.users.disconnected_all', ['email' => $email]);
        $this->r->refresh('audit');
    }

    /** @param array<int,array{id:int,source:string,destination:string}> $aliases */
    private static function aliasText(array $aliases): string
    {
        return implode(', ', array_map(static fn(array $a): string => $a['source'] . ' → ' . $a['destination'], $aliases));
    }

    public function deleteUser(): void
    {
        $id    = (int) ($_POST['delete_user_id'] ?? 0);
        $email = $this->postedEmail('delete_user_id', 'delete_user_email');
        if ($email === null) {
            return;
        }
        if ($this->reauth->confirm((string) ($_POST[Reauth::FIELD] ?? ''), Lang::site('audit.reauth_what_delete', ['email' => $email, 'id' => $id])) === null) {
            return;
        }
        $gone = $this->users->deleteAccount($id, $email, isset($_POST['delete_forwards']));
        $this->r->done = true;
        $this->r->refresh('users', 'stats', 'deleted', 'audit');
        $this->r->data['id'] = $id;

        Mailboxes::disconnect($email);
        $files = Mailboxes::delete($email);
        if ($files['ok']) {
            $this->users->markFilesLeft($email, false);
        }

        $notes = $log = [];
        foreach (['removed' => 'deleted_aliases', 'lists' => 'deleted_lists', 'kept' => 'kept_forwards'] as $part => $key) {
            if ($gone[$part] !== []) {
                $args   = ['list' => self::aliasText($gone[$part]), 'email' => $email];
                $notes[] = t('msg.users.' . $key, $args);
                $log[]   = Lang::site('msg.users.' . $key, $args);
            }
        }
        $this->audit->log('DELETE_USER', trim(Lang::site(match (true) {
            $files['code'] === 0 => 'audit.delete_user_moved',
            $files['ok']         => 'audit.delete_user_nodir',
            default              => 'audit.delete_user_kept',
        }, ['email' => $email, 'id' => $id]) . ' ' . implode(' ', $log)));

        $this->r->success = trim(t('msg.users.deleted', ['email' => $email]) . ' ' . implode(' ', $notes));
        $this->r->keep    = $gone['lists'] !== [] || $gone['kept'] !== [];
        if ($files['ok']) {
            $this->r->success .= ' ' . Mailboxes::deleteText($files['code']);
        } else {
            $this->r->error = Mailboxes::deleteText($files['code']) . ' ' . t('msg.users.files_left_held', ['email' => $email]);
        }
    }

    /** @return array{status:string,msg:string,detail:string,override:bool,aliases:array<int,array{id:int,source:string,destination:string}>} */
    public function classifyName(string $local, string $email, ?string $code = null): array
    {
        $why = (new NamePolicy($this->pdo))->check($local, $email);
        $say = static fn(string $key, array $args = []): string => Lang::t('msg.name.' . $key, $args, $code);
        $out = ['status' => 'free', 'msg' => $say('free'), 'detail' => '', 'override' => false, 'aliases' => []];

        if (isset($why['taken'])) {
            return ['status' => 'taken', 'msg' => $say('taken'), 'detail' => $say('taken_detail', ['email' => $email])] + $out;
        }
        if (isset($why['alias_source'])) {
            $dest = implode('; ', array_column($why['alias_source'], 'destination'));
            return ['status' => 'alias', 'msg' => $say('alias'), 'detail' => $say('alias_detail', ['email' => $email, 'dest' => $dest]), 'aliases' => $why['alias_source']] + $out;
        }
        if (isset($why['pending'])) {
            return ['status' => 'pending', 'msg' => $say('pending'), 'detail' => $say('pending_detail', ['email' => $email])] + $out;
        }

        $reasons = [];
        $first   = null;
        $add = static function (string $status, string $msg, string $reason) use (&$reasons, &$first, $say): void {
            $first ??= [$status, $say($msg)];
            $reasons[] = $reason;
        };
        if (isset($why['reserved_base'])) {
            $add('reserved', 'reserved_base', in_array($why['reserved_base'], self::CA_NAMES, true)
                ? $say('why_ca', ['local' => $local]) : $say('why_system', ['pattern' => $why['reserved_base']]));
        }
        if (isset($why['reserved_list'])) {
            $add('reserved', 'reserved_list', $say('why_list', ['pattern' => $why['reserved_list']]));
        }
        if (isset($why['files_left'])) {
            $add('held', 'held_files', $say('why_files_left', ['email' => $email]));
        }
        if (isset($why['deleted'])) {
            $add('held', 'held_deleted', $say('why_deleted', ['email' => $email, 'when' => substr($why['deleted'], 0, 16), 'days' => Settings::int('deleted_name_hold_days')]));
        }
        if (isset($why['alias_target'])) {
            $add('held', 'held_alias', $say('why_alias_to', ['list' => self::aliasText($why['alias_target']), 'email' => $email]));
            $out['aliases'] = array_map(static fn(array $a): array => ['id' => $a['id'], 'source' => $a['source'], 'destination' => $a['destination']], $why['alias_target']);
        }
        if (isset($why['admin_login'])) {
            $add('held', 'held_admin', $say('why_admin', ['email' => $email]));
        }
        if ($first !== null) {
            [$out['status'], $out['msg']] = $first;
            $out['override'] = true;
            $out['detail']   = implode(' ', $reasons) . ' ' . $say('override_hint');
        }
        return $out;
    }

    private function clearOldMailbox(string $email): bool
    {
        if ($this->names->filesLeft($email)) {
            $f = Mailboxes::delete($email);
            if (!$f['ok']) {
                $this->r->error = t('msg.users.files_left_move_failed', ['email' => $email, 'detail' => Mailboxes::deleteText($f['code'])]);
                return false;
            }
            $this->users->markFilesLeft($email, false);
            $this->audit->log('MAILBOX_FILES', Lang::site('audit.files_moved_on_create', ['email' => $email]));
        }
        if ($this->names->webmailLeft($email) && !$this->forgetWebmail($email)) {
            $this->r->error = t('msg.users.webmail_left_failed', ['email' => $email]);
            return false;
        }
        return true;
    }

    private function forgetWebmail(string $email): bool
    {
        if (!Mailboxes::forgetWebmail($email)) {
            return false;
        }
        $this->names->markWebmailLeft($email, false);
        return true;
    }

    public function createUser(): void
    {
        $local  = Accounts::normalize((string) ($_POST['nu_local'] ?? ''));
        $domain = Accounts::normalize((string) ($_POST['nu_domain'] ?? ''));
        $email  = $local . '@' . $domain;
        $quota  = Quota::parse((string) ($_POST['nu_quota_value'] ?? ''), Quota::normalizeUnit($_POST['nu_quota_unit'] ?? 'MiB'))
            ?? Settings::int('mailbox_default_quota_mb');
        if ($quota === false) {
            $this->r->error = t('msg.common.bad_quota');
            return;
        }
        $limit = $this->postedLimit('nu_send_limit');
        if ($limit === false) {
            return;
        }
        $problem = Accounts::addressProblem($local, $domain, $this->names->domains());
        if ($problem !== null) {
            $this->r->error = t('portal.reg.' . $problem);
            return;
        }
        $pass = $this->postedPassword('nu_password', 'nu_password2', $email);
        if ($pass === null) {
            return;
        }

        $name = $this->classifyName($local, $email);
        $this->r->data['name'] = $name;
        $why = '';
        if (in_array($name['status'], ['taken', 'alias', 'pending'], true)) {
            $this->r->error = $name['msg'] . '. ' . $name['detail'];
            return;
        }
        if ($name['status'] !== 'free') {
            if (empty($_POST['nu_allow_reserved'])) {
                $this->r->error = t('msg.users.need_consent', ['email' => $email, 'why' => mb_strtolower($name['msg'])]);
                return;
            }
            if ($this->reauth->confirm((string) ($_POST[Reauth::FIELD] ?? ''), Lang::site('audit.reauth_what_consent', ['email' => $email])) === null) {
                return;
            }
            $why = mb_strtolower($this->classifyName($local, $email, Lang::defaultLanguage())['msg']);
        }
        if (!$this->limitAllowed($limit, null, $email) || !$this->clearOldMailbox($email)) {
            return;
        }

        try {
            $id = $this->names->create((int) $this->names->domainIdForEmail($email), Password::dovecotHash($pass), $email, $quota, $limit);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            $this->r->error = t('msg.users.exists_race', ['email' => $email]);
            $this->r->refresh('users');
            return;
        }

        $args = ['email' => $email, 'quota' => Quota::display($quota), 'limit' => SendLimit::text($limit, true)];
        $this->audit->log('CREATE_USER', $why === '' ? Lang::site('audit.create_user', $args) : Lang::site('audit.create_user_override', $args + ['why' => $why]));
        $this->r->success = t('msg.users.created', ['email' => $email, 'quota' => Quota::display($quota), 'limit' => SendLimit::text($limit)]);
        $this->r->refresh('users', 'stats', 'audit');
        $this->r->data   = ['id' => $id, 'email' => $email];
        $this->r->values = ['nu_password' => '', 'nu_password2' => '', Reauth::FIELD => ''];
    }

    public function deleteAlias(): void
    {
        $row = $this->names->aliasById((int) ($_POST['alias_id'] ?? 0));
        if ($row === null || Accounts::normalize($row['source']) !== Accounts::normalize((string) ($_POST['alias_source'] ?? ''))) {
            $this->r->error = t('msg.alias.gone');
            return;
        }
        $this->names->deleteAlias($row['id']);
        $args = ['id' => $row['id'], 'source' => $row['source'], 'dest' => $row['destination']];
        $this->audit->log('DELETE_ALIAS', Lang::site('audit.delete_alias', $args));
        $this->r->success = t('msg.alias.deleted', $args);
        $this->r->data['source'] = $row['source'];
        $this->r->refresh('audit');
    }

    public function decidePending(): void
    {
        $reg = new Registration($this->pdo, $this->names);
        $row = $reg->find((int) ($_POST['pending_id'] ?? 0));
        $this->r->refresh('pending', 'audit');
        if ($row === null) {
            $this->r->error = t('msg.pending.gone');
            return;
        }
        $email  = $row['email'];
        $accept = ($_POST['decide_pending'] ?? '') === 'accept';
        if ($accept) {
            $why = (new NamePolicy($this->pdo))->check(explode('@', $email)[0], $email);
            unset($why['pending']);
            if (isset($why['taken']) || isset($why['alias_source'])) {
                $this->r->error = t('msg.pending.name_taken', ['email' => $email]);
                return;
            }
            if (!$this->clearOldMailbox($email)) {
                return;
            }
            $reg->approve($row);
            $this->r->refresh('users', 'stats', 'reg');
        } else {
            $reg->remove((int) $row['id']);
        }
        $this->audit->log($accept ? 'PENDING_ACCEPT' : 'PENDING_REJECT', Lang::site($accept ? 'audit.pending_accept' : 'audit.pending_reject', ['email' => $email]));
        $this->r->success = t($accept ? 'msg.pending.accepted' : 'msg.pending.rejected', ['email' => $email]);
    }

    public function restoreUser(): void
    {
        $email = Accounts::normalize((string) ($_POST['restore_email'] ?? ''));
        $stamp = (string) ($_POST['restore_stamp'] ?? '');
        $found = array_filter(Mailboxes::quarantine() ?? [], static fn(array $q): bool => $q['email'] === $email && $q['stamp'] === $stamp);
        if ($found === [] || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->r->error = t('cmd.restore_2');
            $this->r->refresh('deleted');
            return;
        }
        $domainId = $this->names->domainIdForEmail($email);
        if ($domainId === null || $this->names->exists($email) || $this->names->aliasesFrom($email) !== []) {
            $this->r->error = t('msg.restore.name_taken', ['email' => $email]);
            return;
        }
        $pass = $this->postedPassword('restore_password', 'restore_password2', $email);
        if ($pass === null || $this->reauth->confirm((string) ($_POST[Reauth::FIELD] ?? ''), Lang::site('audit.reauth_what_restore', ['email' => $email])) === null) {
            return;
        }
        $code = Mailboxes::restore($email, $stamp);
        if ($code !== 0) {
            $this->r->error = Mailboxes::restoreText($code);
            return;
        }
        try {
            $this->names->create($domainId, Password::dovecotHash($pass), $email, Settings::int('mailbox_default_quota_mb'));
            $this->names->forgetDeleted($email);
        } catch (Throwable $e) {
            Mailboxes::delete($email);
            throw $e;
        }
        $this->audit->log('RESTORE_USER', Lang::site('audit.restore_user', ['email' => $email]));
        $this->r->success = t('msg.restore.done', ['email' => $email]);
        $this->r->values  = ['restore_password' => '', 'restore_password2' => '', Reauth::FIELD => ''];
        $this->r->refresh('users', 'stats', 'deleted', 'audit');
    }

    public function ajaxDeleted(): void
    {
        $rows = Mailboxes::quarantine();
        Http::json([
            'html'  => View::render(Ui::TPL . '/partials/deleted_rows.php', ['rows' => $rows]),
            'count' => count($rows ?? []),
        ] + ($rows === null ? ['warning' => t('msg.restore.unavailable')] : []));
    }

    public function ajaxPending(): void
    {
        $rows = (new Registration($this->pdo, $this->names))->pending();
        Http::json(['html' => View::render(Ui::TPL . '/partials/pending_rows.php', ['rows' => $rows]), 'count' => count($rows)]);
    }

    public function ajaxConnections(): void
    {
        $email = $this->users->emailById((int) ($_POST['id'] ?? $_GET['id'] ?? 0));
        $rows  = $email === null ? null : Mailboxes::connections($email);
        Http::json([
            'ok'   => $rows !== null,
            'html' => View::render(Ui::TPL . '/partials/connection_rows.php', ['rows' => $rows]),
        ]);
    }

    public function ajaxDeleteInfo(): void
    {
        $email = $this->users->emailById((int) ($_POST['id'] ?? $_GET['id'] ?? 0));
        Http::json([
            'ok'       => $email !== null,
            'forwards' => $email === null ? [] : array_map(static fn(array $a): string => $a['source'] . ' → ' . $a['destination'], $this->names->aliasesFrom($email)),
        ]);
    }

    public function ajaxCheckUser(): void
    {
        $local   = Accounts::normalize((string) ($_POST['local'] ?? $_GET['local'] ?? ''));
        $domain  = Accounts::normalize((string) ($_POST['domain'] ?? $_GET['domain'] ?? ''));
        $problem = Accounts::addressProblem($local, $domain, $this->names->domains());
        if ($problem !== null) {
            Http::json(['ok' => false, 'msg' => t('portal.reg.' . $problem)]);
        }
        $email = $local . '@' . $domain;
        Http::json(['ok' => true, 'email' => $email] + $this->classifyName($local, $email));
    }

    public function ajaxSentToday(): void
    {
        $id  = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
        $now = $this->users->limits($id);
        if ($now === null) {
            Http::json(['ok' => false]);
        }
        $global = Settings::int('daily_send_limit');
        Http::json([
            'ok'         => true,
            'sent'       => $this->users->sentToday($now['email']),
            'limit'      => $now['limit'] ?? $global,
            'global'     => $global,
            'individual' => $now['limit'] !== null,
        ]);
    }

    public function ajaxQuotaUsage(): void
    {
        $ids    = array_slice(array_unique(array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? $_GET['ids'] ?? ''))))), 0, 100);
        $result = [];
        foreach ($this->users->emailsByIds($ids) as $id => $email) {
            $quota = Mailboxes::quota($email);
            if ($quota !== null) {
                $result[$id] = $quota;
            }
        }
        Http::json(['usage' => (object) $result]);
    }

    public function ajaxUserIps(): void
    {
        Http::json(['flags' => $this->users->ipFlags((int) ($_POST['id'] ?? $_GET['id'] ?? 0))]);
    }

    public function ajaxUsers(): void
    {
        $q      = ListQuery::read();
        $sort   = UserAdminRepository::sort($q['sort']);
        $total  = $this->users->count($q['search']);
        $page   = Pagination::clamp($q['page'], $total, $q['per']);

        Http::json([
            'html'       => View::render(Ui::TPL . '/partials/user_rows.php', ['users' => $this->users->rows($q['search'], $sort, $q['per'], ($page - 1) * $q['per'])]),
            'pagination' => Pagination::render($page, $q['per'], $total, 'users'),
            'page'       => $page,
            'total'      => $total,
        ]);
    }
}
