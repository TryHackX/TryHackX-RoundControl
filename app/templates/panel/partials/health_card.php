<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\View;

use function App\I18n\h;

/**
 * @var string $csrf
 * @var array{state:string,at:?int,items:array<int,array<string,string>>} $health
 */
?>
<div class="settings-card settings-card--wide health-card" id="health-card" data-list="health" data-state="<?= $health['state'] ?>">
    <?= Ui::cardHead('ri-heart-pulse-line', 'panel.health.title', '<button type="button" class="btn btn-small btn-secondary" data-action="check-now"><i class="ri-refresh-line" aria-hidden="true"></i> ' . h('panel.health.check') . '</button>') ?>
    <div class="settings-card-body" id="health-body"><?= View::render(__DIR__ . '/health.php', ['report' => $health]) ?></div>
</div>
