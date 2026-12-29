<?php
declare(strict_types=1);

use App\Support\Html;

use function App\I18n\h;
use function App\I18n\t;

/** @var array<int,array{type:string,ip_address:string,jail:string,reason:string,perm:bool,until_epoch:?int}> $bans */
$left = static function (int $end): string {
    $m = max(1, (int) ceil(($end - time()) / 60));
    [$d, $h, $min] = [intdiv($m, 1440), intdiv($m % 1440, 60), $m % 60];
    $part = static fn(int $n, string $unit): string => $n . ' ' . t('rows.unit_' . $unit);
    return $d > 0 ? $part($d, 'd') . ' ' . $part($h, 'h') : ($h > 0 ? $part($h, 'h') . ' ' . $part($min, 'min') : $part($min, 'min'));
};
if ($bans === []): ?>
<tr class="empty-row"><td colspan="5" class="empty-state-text"><?= h('rows.no_bans') ?></td></tr>
<?php endif;
foreach ($bans as $b):
    $ip   = Html::e($b['ip_address']);
    $end  = $b['until_epoch'];
    $sort = $b['perm'] ? PHP_INT_MAX : ($end ?? PHP_INT_MAX - 1); ?>
<tr data-ip="<?= $ip ?>">
    <td><span class="<?= $b['type'] === 'local' ? 'badge-type-local' : 'badge-jail jail-' . Html::e($b['jail']) ?>"><?= $b['type'] === 'local' ? h('rows.portal') : Html::e($b['jail']) ?></span></td>
    <td><strong><?= Html::ip($b['ip_address']) ?></strong></td>
    <td><?= Html::e($b['reason']) ?></td>
    <td data-sort="<?= $sort ?>">
        <?php if ($b['perm']): ?><?= h('msg.bans.until_perma') ?>
        <?php elseif ($end === null): ?><span class="text-placeholder"><?= h('msg.bans.until_unknown') ?></span>
        <?php else: ?><?= date('Y-m-d H:i', $end) ?><div class="ban-remaining"><?= h('rows.remaining', ['time' => $left($end)]) ?></div><?php endif; ?>
    </td>
    <td>
        <button type="button" class="btn-action btn-manage" data-action="manage-ban" data-ip="<?= $ip ?>" data-type="<?= Html::e($b['type']) ?>" data-jail="<?= Html::e($b['jail']) ?>" aria-label="<?= h('rows.manage_aria', ['ip' => $b['ip_address']]) ?>"><i class="ri-settings-3-line" aria-hidden="true"></i> <?= h('rows.manage') ?></button>
    </td>
</tr>
<?php endforeach; ?>
