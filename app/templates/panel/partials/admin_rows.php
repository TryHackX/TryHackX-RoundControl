<?php
declare(strict_types=1);

use App\Panel\LogRepository;
use App\Support\Html;
use App\Support\Ip;

use function App\I18n\h;

/** @var iterable<array<string,mixed>> $rows */
$any = false;
foreach ($rows as $r):
    $any  = true;
    $ip   = (string) Ip::toStr((string) $r['ip']);
    $text = (string) $r['details']; ?>
<tr>
    <td><?= Html::e($r['created_at']) ?></td>
    <td class="mail-cell"><strong><?= Html::e($r['username']) ?></strong></td>
    <td class="ips-cell"><?php if ($r['success']): ?><?= Html::ip($ip) ?><?php else: ?><button type="button" class="badge-ip" data-action="ban-ip" data-ip="<?= Html::e($ip) ?>" title="<?= h('rows.ban_ip_title') ?>"><?= Html::ip($ip) ?></button><?php endif; ?></td>
    <td><span class="badge <?= $r['success'] ? 'badge-success' : 'badge-danger' ?>"><?= h($r['success'] ? 'rows.success' : 'rows.error') ?></span></td>
    <td><?= in_array($text, LogRepository::DETAILS, true) ? h('rows.detail.' . $text) : Html::e($text) ?></td>
</tr>
<?php endforeach;
if (!$any): ?>
<tr class="empty-row"><td colspan="5" class="empty-state-text"><?= h('rows.empty_entries') ?></td></tr>
<?php endif; ?>
