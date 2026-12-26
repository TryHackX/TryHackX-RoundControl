<?php
declare(strict_types=1);

use App\Support\Html;

use function App\I18n\h;

/** @var array{state:string,at:?int,items:array<int,array{id:string,state:string,text:string,fix:string}>} $report */
$bad  = array_values(array_filter($report['items'], static fn(array $i): bool => $i['state'] !== 'ok'));
$good = array_values(array_filter($report['items'], static fn(array $i): bool => $i['state'] === 'ok'));
$dots = ['ok' => 'ok', 'warn' => 'warn', 'fail' => 'fail', 'stale' => 'warn', 'none' => 'off'];
$list = static function (array $items) use ($dots): void {
    foreach ($items as $i): ?>
        <li class="state-row"><span class="dot dot--<?= $dots[$i['state']] ?>" role="img" aria-label="<?= h('panel.health.state_' . $i['state']) ?>"></span><span class="state-text"><?= Html::e($i['text']) ?></span><?php if ($i['fix'] !== ''): ?><code class="state-fix"><?= Html::e($i['fix']) ?></code><?php endif; ?></li>
    <?php endforeach;
};
?>
<p class="summary-line"><span class="dot dot--<?= $dots[$report['state']] ?>" aria-hidden="true"></span> <?= h('panel.health.sum_' . $report['state'], ['n' => count($bad), 'when' => $report['at'] === null ? '' : date('Y-m-d H:i', $report['at'])]) ?></p>
<?php if ($bad !== []): ?><ul class="state-list"><?php $list($bad); ?></ul><?php endif; ?>
<?php if ($good !== []): ?>
<details class="state-more">
    <summary><?= h('panel.health.good', ['n' => count($good)]) ?></summary>
    <ul class="state-list"><?php $list($good); ?></ul>
</details>
<?php endif; ?>
