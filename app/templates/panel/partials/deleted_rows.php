<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\Html;

use function App\I18n\h;

/** @var array<int,array{email:string,stamp:string,kb:int,purge:int}>|null $rows */
if ($rows === null): ?>
<?= Ui::notice('warn', 'panel.deleted.unavailable') ?>
<?php elseif ($rows === []): ?>
<p class="empty-state-text"><?= h('panel.deleted.none') ?></p>
<?php else: ?>
<ul class="item-list">
<?php foreach ($rows as $r):
    $when = \DateTimeImmutable::createFromFormat('YmdHis', $r['stamp']);
    $size = $r['kb'] >= 1048576 ? round($r['kb'] / 1048576, 1) . ' GiB' : ($r['kb'] >= 1024 ? round($r['kb'] / 1024, 1) . ' MiB' : $r['kb'] . ' KiB'); ?>
    <li class="item-row">
        <div class="item-main">
            <span class="item-title"><?= Html::e($r['email']) ?></span>
            <span class="item-sub"><?= h('panel.deleted.row', ['when' => $when ? $when->format('Y-m-d H:i') : $r['stamp'], 'size' => $size]) ?> <?= $r['purge'] > 0 ? h('panel.deleted.purge', ['date' => date('Y-m-d', $r['purge'])]) : '' ?></span>
        </div>
        <div class="item-actions">
            <button type="button" class="btn btn-small" data-action="restore-user" data-email="<?= Html::e($r['email']) ?>" data-stamp="<?= Html::e($r['stamp']) ?>"><i class="ri-arrow-go-back-line" aria-hidden="true"></i> <?= h('panel.deleted.restore') ?></button>
        </div>
    </li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
