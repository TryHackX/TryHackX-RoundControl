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
    $type = (string) $r['action_type']; ?>
<tr>
    <td><?= Html::e($r['created_at']) ?></td>
    <td class="mail-cell"><strong><?= Html::e($r['admin_email']) ?></strong></td>
    <td class="ips-cell"><?= Html::ip(Ip::toStr((string) $r['ip'])) ?></td>
    <td><span class="<?= str_starts_with($type, 'REAUTH') ? 'badge badge-danger' : 'badge-type-local' ?>" title="<?= Html::e($type) ?>"><?= Html::e(LogRepository::actionName($type)) ?></span></td>
    <td><?= Html::e($r['details']) ?></td>
</tr>
<?php endforeach;
if (!$any): ?>
<tr class="empty-row"><td colspan="5" class="empty-state-text"><?= h('rows.empty_entries') ?></td></tr>
<?php endif; ?>
