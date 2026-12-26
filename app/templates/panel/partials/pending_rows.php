<?php
declare(strict_types=1);

use App\Support\Html;

use function App\I18n\h;

/** @var array<int,array{id:int,email:string,ip:string,created_at:string}> $rows */
if ($rows === []): ?>
<p class="empty-state-text"><?= h('panel.pending.none') ?></p>
<?php else: ?>
<ul class="item-list">
<?php foreach ($rows as $r):
    $em = Html::e($r['email']); ?>
    <li class="item-row">
        <div class="item-main">
            <span class="item-title"><?= $em ?></span>
            <span class="item-sub"><?= Html::e($r['created_at']) ?> · <button type="button" class="badge-ip" data-action="search-ip" data-ip="<?= Html::e($r['ip']) ?>" title="<?= h('rows.search_ip_title') ?>"><?= Html::e($r['ip']) ?></button></span>
        </div>
        <div class="item-actions">
            <button type="button" class="btn btn-small btn-success" data-action="decide-pending" data-id="<?= (int) $r['id'] ?>" data-decision="accept" data-email="<?= $em ?>"><i class="ri-check-line" aria-hidden="true"></i> <?= h('panel.pending.accept') ?></button>
            <button type="button" class="btn btn-small btn-secondary" data-action="decide-pending" data-id="<?= (int) $r['id'] ?>" data-decision="reject" data-email="<?= $em ?>"><i class="ri-close-line" aria-hidden="true"></i> <?= h('panel.pending.reject') ?></button>
        </div>
    </li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
