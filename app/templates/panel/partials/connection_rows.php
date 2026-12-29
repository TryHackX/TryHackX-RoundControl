<?php
declare(strict_types=1);

use App\Panel\BanGuard;
use App\Panel\Ui;
use App\Support\Html;

use function App\I18n\h;

/** @var array<int,array{service:string,ip:string,count:int}>|null $rows */
if ($rows === null): ?>
<?= Ui::notice('warn', 'panel.connections.unavailable') ?>
<?php elseif ($rows === []): ?>
<p class="empty-state-text"><?= h('panel.connections.none') ?></p>
<?php else: ?>
<ul class="item-list">
<?php foreach ($rows as $r): ?>
    <li class="item-row">
        <div class="item-main">
            <span class="item-title"><?= $r['ip'] === '' || BanGuard::isServer($r['ip']) ? h('panel.connections.local') : Html::e($r['ip']) ?></span>
            <span class="item-sub"><?= Html::e(strtoupper($r['service'])) ?> · <?= h('panel.connections.count', ['n' => $r['count']]) ?></span>
        </div>
    </li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
