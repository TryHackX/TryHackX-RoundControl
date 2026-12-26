<?php
declare(strict_types=1);

use App\Support\Html;
use App\Support\Ip;

use function App\I18n\h;

/** @var iterable<array<string,mixed>> $rows */
$any = false;
foreach ($rows as $r):
    $any = true;
    $ip  = (string) Ip::toStr((string) $r['ip']); ?>
<tr>
    <td><?= Html::e($r['banned_at']) ?></td>
    <td class="ips-cell"><button type="button" class="badge-ip" data-action="search-ip" data-ip="<?= Html::e($ip) ?>" title="<?= h('rows.search_ip_title') ?>"><?= Html::ip($ip) ?></button></td>
    <td><span class="badge-jail jail-<?= Html::e($r['jail']) ?>"><?= $r['jail'] === 'portal' ? h('rows.portal') : Html::e($r['jail']) ?></span></td>
    <td><?= $r['reason'] !== null && $r['reason'] !== '' ? Html::e($r['reason']) : h('rows.source.' . $r['source']) ?></td>
    <td><?php if ($r['ended_at'] !== null): ?><?= Html::e($r['ended_at']) ?> <span class="ban-remaining"><?= h('rows.ended_by.' . $r['ended_by']) ?></span><?php else: ?><span class="badge badge-warning"><?= h('rows.still_banned') ?></span><?php if ($r['until_ts'] !== null): ?> <span class="ban-remaining"><?= h('rows.until_title', ['date' => $r['until_ts']]) ?></span><?php endif; ?><?php endif; ?></td>
</tr>
<?php endforeach;
if (!$any): ?>
<tr class="empty-row"><td colspan="5" class="empty-state-text"><?= h('rows.empty_entries') ?></td></tr>
<?php endif; ?>
