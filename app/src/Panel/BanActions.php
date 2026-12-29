<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AuditLog;
use App\I18n\Lang;
use App\Support\Http;
use App\Support\Ip;
use App\Support\View;
use App\System\Fail2ban;
use App\System\JailConfig;

use function App\I18n\t;

final class BanActions
{
    public const PERMANENT = 'panel-permaban';
    public const LONG_BAN  = 86400;
    public const DURATIONS = [3600, 21600, 86400, 259200, 604800, 2592000, 7776000];

    public function __construct(
        private BanRepository $bans,
        private TempBans $tempBans,
        private BanHistory $history,
        private AuditLog $audit,
        private Reauth $reauth,
        private ActionResult $r,
    ) {}

    public static function durationText(int $seconds, bool $audit = false): string
    {
        $code = $audit ? Lang::defaultLanguage() : null;
        [$key, $n] = match (true) {
            $seconds >= 172800 => ['msg.bans.dur_days', intdiv($seconds, 86400)],
            $seconds >= 3600   => ['msg.bans.dur_hours', intdiv($seconds, 3600)],
            default            => ['msg.bans.dur_minutes', intdiv($seconds, 60)],
        };
        return Lang::t($key, ['n' => $n], $code);
    }

    private function refused(string $ip): bool
    {
        $why = BanGuard::refusal($ip);
        if ($why !== null) {
            $this->r->error = $why;
        }
        return $why !== null;
    }

    private function longBanOk(string $ip, ?int $seconds): bool
    {
        if ($seconds !== null && $seconds >= 0 && $seconds <= self::LONG_BAN) {
            return true;
        }
        return $this->reauth->required('long_ban', Lang::site('audit.reauth_what_ban', ['ip' => $ip]));
    }

    public function banUserIp(): void
    {
        $ip = trim((string) ($_POST['ban_ip'] ?? ''));
        if ($this->refused($ip)) {
            return;
        }
        $minutes = (int) ($_POST['ban_duration'] ?? 0);
        if ($minutes < 1 || $minutes > intdiv(TempBans::MAX_SECONDS, 60)) {
            $this->r->error = t('msg.bans.duration_range', ['max' => intdiv(TempBans::MAX_SECONDS, 60)]);
            return;
        }
        if (!$this->longBanOk($ip, $minutes * 60)) {
            return;
        }
        $reason = trim((string) ($_POST['ban_reason'] ?? ''));
        $reason = $reason === '' ? Lang::site('audit.ban_reason_default') : $reason;
        $note   = trim((string) ($_POST['ban_note'] ?? ''));
        $reason = mb_substr($note === '' ? $reason : $reason . ' - ' . $note, 0, 240);

        $firewall = $this->tempBans->ban($ip, max(TempBans::MIN_SECONDS, $minutes * 60));
        $this->bans->ban((string) Ip::toBin($ip), $minutes, $reason);
        $this->history->start($ip, BanHistory::PORTAL, $reason, 'panel', $minutes * 60);
        if ($firewall) {
            $this->history->start($ip, TempBans::JAIL, $reason, 'panel', $minutes * 60);
        }
        $args = ['ip' => $ip, 'dur' => self::durationText($minutes * 60)];
        $this->audit->log('BAN_IP', Lang::site($firewall ? 'audit.ban_ip_f2b' : 'audit.ban_ip_local',
            ['ip' => $ip, 'dur' => self::durationText($minutes * 60, true), 'reason' => $reason]));
        $this->r->success = t($firewall ? 'msg.bans.banned_f2b' : 'msg.bans.banned_local', $args)
            . ($firewall && str_contains($ip, ':') ? ' ' . t('msg.bans.v6_note') : '');
        $this->r->keep = !$firewall;
        $this->r->refresh('bans', 'stats');
    }

    public function fail2banBanIp(): void
    {
        $ip   = trim((string) ($_POST['f2b_ip'] ?? ''));
        $jail = (string) ($_POST['f2b_jail'] ?? '');
        if ($this->refused($ip)) {
            return;
        }
        if ($jail === TempBans::JAIL || !in_array($jail, Fail2ban::jails() ?? [], true)) {
            $this->r->error = t('msg.f2b.bad_jail');
            return;
        }
        $seconds = $jail === self::PERMANENT ? -1 : JailConfig::banSeconds($jail);
        if (!$this->longBanOk($ip, $seconds)) {
            return;
        }
        if (!Fail2ban::ban($jail, $ip)) {
            $this->r->error = t('msg.f2b.ban_failed');
            return;
        }
        $this->history->start($ip, $jail, null, 'panel', $seconds !== null && $seconds > 0 ? $seconds : null);
        $this->audit->log('F2B_BAN', Lang::site('audit.f2b_ban', ['ip' => $ip, 'jail' => $jail]));
        $this->r->success = t('msg.f2b.banned', ['ip' => $ip, 'jail' => $jail]);
        $this->r->refresh('bans', 'stats');
    }

    public function moveBan(): void
    {
        $ip   = trim((string) ($_POST['ip'] ?? ''));
        $from = (string) ($_POST['from_jail'] ?? '');
        $to   = (string) ($_POST['to_jail'] ?? '');
        if ($this->refused($ip)) {
            return;
        }
        $jails = Fail2ban::jails() ?? [];
        if (!in_array($to, $jails, true) || ($from !== '' && !in_array($from, $jails, true))) {
            $this->r->error = t('msg.f2b.bad_jail');
            return;
        }
        $seconds = $to === self::PERMANENT ? -1 : JailConfig::banSeconds($to);
        if ($to === TempBans::JAIL) {
            $seconds = (int) ($_POST['duration'] ?? 0);
            if ($seconds < 3600 || $seconds > TempBans::MAX_SECONDS) {
                $this->r->error = t('msg.scan.bad_duration');
                return;
            }
        }
        if (!$this->longBanOk($ip, $seconds)) {
            return;
        }
        // Ban in the target first: the other order leaves the address banned nowhere when the ban fails.
        if (!($to === TempBans::JAIL ? $this->tempBans->ban($ip, (int) $seconds) : Fail2ban::ban($to, $ip))) {
            $this->r->error = t('msg.f2b.move_failed');
            return;
        }
        $timed = $to === TempBans::JAIL;
        $this->history->start($ip, $to, null, 'panel', $seconds !== null && $seconds > 0 ? $seconds : null);
        $args = ['ip' => $ip, 'from' => $from, 'to' => $to];
        $this->audit->log('MOVE_BAN', $timed
            ? Lang::site('audit.move_ban_for', $args + ['dur' => self::durationText((int) $seconds, true)])
            : Lang::site('audit.move_ban', $args));
        $this->r->success = $timed ? t('msg.bans.moved_for', $args + ['dur' => self::durationText((int) $seconds)]) : t('msg.bans.moved', $args);
        $this->r->refresh('bans', 'stats');
        if ($from !== '' && $from !== $to) {
            if (!Fail2ban::unban($from, $ip)) {
                $this->r->error = t('msg.bans.moved_unban_failed', $args);
                return;
            }
            $this->history->end($ip, $from, 'panel');
            if ($from === TempBans::JAIL) {
                $this->tempBans->forget($ip);
            }
        }
    }

    public function unbanIp(): void
    {
        $ip  = trim((string) ($_POST['ip'] ?? ''));
        $bin = Ip::toBin($ip);
        if ($bin === null) {
            $this->r->error = t('msg.common.bad_ip');
            return;
        }
        $where  = Fail2ban::where($ip);
        $failed = $where === null || ($where !== [] && !Fail2ban::unbanEverywhere($ip));
        $places = $failed ? [] : (array) $where;
        if ($this->bans->remove($bin)) {
            array_unshift($places, Lang::t('rows.portal'));
        }
        if (!$failed) {
            $this->tempBans->forget($ip);
        }
        $this->history->end($ip, $failed ? BanHistory::PORTAL : null, 'panel');
        $list = implode(', ', $places);
        $this->audit->log('UNBAN_IP', Lang::site($failed ? 'audit.unban_partial' : 'audit.unban_ip', ['ip' => $ip, 'list' => $list === '' ? '-' : $list]));
        $this->r->refresh('bans', 'stats');
        if ($failed) {
            $this->r->error = t('msg.bans.unban_partial', ['ip' => $ip]);
            return;
        }
        $this->r->success = $places === [] ? t('msg.bans.not_banned', ['ip' => $ip]) : t('msg.bans.unbanned', ['ip' => $ip, 'list' => $list]);
    }

    public function ajaxOverview(): void
    {
        $banned = Fail2ban::banned();
        Http::json([
            'ok'        => true,
            'available' => $banned !== null,
            'jails'     => array_keys($banned ?? []),
            'count'     => count($this->addresses($banned ?? [])),
        ]);
    }

    public function ajaxBans(): void
    {
        $banned = Fail2ban::banned();
        $rows   = $this->rows($banned ?? []);
        $out    = [
            'html'      => View::render(Ui::TPL . '/partials/ban_rows.php', ['bans' => $rows]),
            'count'     => count(array_unique(array_column($rows, 'ip_address'))),
            'available' => $banned !== null,
            'jails'     => array_keys($banned ?? []),
        ];
        if ($banned === null) {
            $out['warning'] = t('msg.bans.f2b_silent');
        }
        Http::json($out);
    }

    /**
     * @param array<string,string[]> $banned
     * @return string[]
     */
    private function addresses(array $banned): array
    {
        $ips = array_column($this->bans->activeLocal(), 'ip_address');
        foreach ($banned as $list) {
            $ips = array_merge($ips, $list);
        }
        return array_values(array_unique($ips));
    }

    /**
     * @param array<string,string[]> $banned
     * @return array<int,array<string,mixed>>
     */
    public function rows(array $banned): array
    {
        $rows = $this->bans->activeLocal();
        $ends = [];
        if (isset($banned[TempBans::JAIL])) {
            try {
                $lifted = $this->tempBans->expire(25);
                $banned[TempBans::JAIL] = array_values(array_diff($banned[TempBans::JAIL], $lifted));
                $ends = $this->tempBans->ends();
            } catch (\Throwable $e) {
                error_log('mailpanel: timed bans: ' . $e->getMessage());
            }
        }
        foreach ($banned as $jail => $ips) {
            if ($ips === []) {
                continue;
            }
            $times = $jail === self::PERMANENT ? [] : (Fail2ban::endTimes($jail) ?? []);
            foreach ($ips as $ip) {
                $perm = $jail === self::PERMANENT || ($times[$ip]['perm'] ?? false);
                $end  = $jail === TempBans::JAIL ? ($ends[(string) Ip::toStr((string) Ip::toBin($ip))] ?? $times[$ip]['end'] ?? null) : ($times[$ip]['end'] ?? null);
                $rows[] = [
                    'type'        => 'fail2ban',
                    'ip_address'  => $ip,
                    'jail'        => $jail,
                    'reason'      => t(match ($jail) {
                        self::PERMANENT => 'msg.bans.reason_perma',
                        TempBans::JAIL  => 'msg.bans.reason_temp',
                        default         => 'msg.bans.reason_auto',
                    }, ['jail' => $jail]),
                    'perm'        => $perm,
                    'until_epoch' => $perm ? null : $end,
                ];
            }
        }
        return $rows;
    }
}
