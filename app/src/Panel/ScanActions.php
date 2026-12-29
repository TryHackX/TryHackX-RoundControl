<?php
declare(strict_types=1);

namespace App\Panel;

use App\Admin\AuditLog;
use App\I18n\Lang;
use App\Support\Http;
use App\Support\Ip;
use App\System\Fail2ban;
use App\System\LogScanner;
use PDO;

use function App\I18n\t;

final class ScanActions
{
    private const MAX_ROWS = 500;

    public function __construct(
        private PDO $pdo,
        private TempBans $tempBans,
        private BanHistory $history,
        private AuditLog $audit,
        private Reauth $reauth,
        private ActionResult $r,
    ) {}

    public function ajaxScan(): void
    {
        [$from, $to] = $this->range((string) ($_GET['from'] ?? ''), (string) ($_GET['to'] ?? ''));
        $source = (string) ($_GET['source'] ?? '');
        $answer = ['from' => $from, 'to' => $to, 'source' => $source, 'pairs' => []];

        if ($source === 'db') {
            $rows = $this->registrations($from, $to);
        } elseif (in_array($source, LogScanner::SOURCES, true)) {
            $scan = LogScanner::scan($from, $to, $source);
            if ($scan['code'] !== 0) {
                Http::json($answer + ['error' => $scan['code'] === 124 ? t('msg.scan.timeout') : t('msg.scan.not_run', ['code' => $scan['code']])]);
            }
            $rows = $scan['rows'];
            $answer['log_from'] = $scan['log_from'];
        } else {
            Http::json($answer + ['error' => t('msg.scan.bad_source')]);
        }

        usort($rows, static fn(array $a, array $b): int => $b['c'] <=> $a['c']);
        foreach ($rows as $row) {
            if ($row['c'] < 1 || BanGuard::skipped($row['ip'])) {
                continue;
            }
            if (Ip::same($row['ip'], Ip::raw())) {
                $row['own'] = true;
            }
            $answer['pairs'][] = $row;
            if (count($answer['pairs']) >= self::MAX_ROWS) {
                break;
            }
        }
        Http::json($answer);
    }

    /** @return array{0:string,1:string} */
    private function range(string $from, string $to): array
    {
        $valid = static fn(string $d): bool => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        $to    = $valid($to) ? $to : date('Y-m-d');
        $from  = $valid($from) ? $from : date('Y-m-d', strtotime('-60 days'));
        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    /** @return array<int,array{ip:string,svc:string,c:int}> */
    private function registrations(string $from, string $to): array
    {
        $s = $this->pdo->prepare(
            "SELECT INET6_NTOA(ip) AS ip, COUNT(*) AS c FROM registration_events
             WHERE status IN ('failed','blocked') AND created_at >= ? AND created_at < ? + INTERVAL 1 DAY GROUP BY registration_events.ip"
        );
        $s->execute([$from, $to]);
        return array_map(static fn(array $r): array => ['ip' => (string) $r['ip'], 'svc' => 'registration', 'c' => (int) $r['c']], $s->fetchAll());
    }

    public function scanBan(): void
    {
        $ip   = trim((string) ($_POST['ip'] ?? ''));
        $mode = trim((string) ($_POST['mode'] ?? ''));
        $why  = BanGuard::refusal($ip);
        if ($why !== null) {
            $this->r->error = $why;
            return;
        }
        $perma   = $mode === 'perma';
        $seconds = (int) $mode;
        if (!$perma && ($seconds < 3600 || $seconds > TempBans::MAX_SECONDS)) {
            $this->r->error = t('msg.scan.bad_duration');
            return;
        }
        if (($perma || $seconds > BanActions::LONG_BAN) && !$this->reauth->required('long_ban', Lang::site('audit.reauth_what_ban', ['ip' => $ip]))) {
            return;
        }
        $jail = $perma ? BanActions::PERMANENT : TempBans::JAIL;
        if (!($perma ? Fail2ban::ban($jail, $ip) : $this->tempBans->ban($ip, $seconds))) {
            $this->r->error = t('msg.scan.ban_failed', ['jail' => $jail]);
            return;
        }
        $this->history->start($ip, $jail, null, 'scanner', $perma ? null : $seconds);
        $this->audit->log('F2B_BAN', $perma
            ? Lang::site('audit.scan_ban_perma', ['ip' => $ip])
            : Lang::site('audit.scan_ban_temp', ['ip' => $ip, 'label' => BanActions::durationText($seconds, true)]));
        $label = $perma ? t('msg.scan.label_perma') : BanActions::durationText($seconds);
        $this->r->success = t('msg.scan.banned', ['ip' => $ip, 'label' => $label]);
        $this->r->data['label'] = $label;
        $this->r->refresh('bans', 'stats');
    }
}
