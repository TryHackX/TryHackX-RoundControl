<?php
declare(strict_types=1);

use App\Panel\LogRepository;
use App\Support\Html;
use App\Support\Ip;

use function App\I18n\h;

/** @var iterable<array<string,mixed>> $rows */
$badges = ['success' => 'badge-success', 'pending' => 'badge-warning', 'blocked' => 'badge-danger', 'failed' => 'badge-danger'];
$any    = false;
foreach ($rows as $r):
    $any    = true;
    $ip     = (string) Ip::toStr((string) $r['ip']);
    $status = isset($badges[$r['status']]) ? (string) $r['status'] : 'failed';
    $reason = (string) $r['reason']; ?>
<tr>
    <td><?= Html::e($r['created_at']) ?></td>
    <td class="ips-cell"><button type="button" class="badge-ip" data-action="search-ip" data-ip="<?= Html::e($ip) ?>" title="<?= h('rows.search_ip_title') ?>"><?= Html::ip($ip) ?></button></td>
    <td class="mail-cell"><?= Html::e($r['email']) ?></td>
    <td><span class="badge <?= $badges[$status] ?>"><?= h('rows.reg_status.' . $status) ?></span></td>
    <td><?= in_array($reason, LogRepository::REASONS, true) ? h('rows.reason.' . $reason) : Html::e($reason) ?></td>
</tr>
<?php endforeach;
if (!$any): ?>
<tr class="empty-row"><td colspan="5" class="empty-state-text"><?= h('rows.empty_events') ?></td></tr>
<?php endif; ?>
