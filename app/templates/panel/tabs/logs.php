<?php
declare(strict_types=1);

use App\Panel\Ui;
use App\Support\Html;

use function App\I18n\h, App\I18n\html, App\I18n\t;

/**
 * @var string $tab
 * @var array<string,array<string,mixed>> $lists
 * @var string $retentionNote
 */
$tables = [
    'reg'   => ['ri-user-add-line', [
        Ui::th('reg', 'created', t('panel.logs.th.time')),
        Ui::th('reg', 'ip', t('panel.logs.th.ip')),
        Ui::th('reg', 'email', t('panel.logs.th.email')),
        Ui::th('reg', 'status', t('panel.logs.th.status')),
        Ui::plainTh('panel.logs.th.info'),
    ]],
    'admin' => ['ri-shield-user-line', [
        Ui::th('admin', 'created', t('panel.logs.th.time')),
        Ui::th('admin', 'email', t('panel.logs.th.admin_email')),
        Ui::th('admin', 'ip', t('panel.logs.th.ip')),
        Ui::th('admin', 'status', t('panel.logs.th.status')),
        Ui::plainTh('panel.logs.th.details'),
    ]],
    'audit' => ['ri-file-shield-2-line', [
        Ui::th('audit', 'created', t('panel.logs.th.time')),
        Ui::th('audit', 'admin', t('panel.logs.th.administrator')),
        Ui::th('audit', 'ip', t('panel.logs.th.admin_ip')),
        Ui::th('audit', 'action', t('panel.logs.th.action')),
        Ui::plainTh('panel.logs.th.details'),
    ]],
];
?>
<section <?= Ui::tab('logs', $tab) ?>>
    <div class="search-bar">
        <div class="adv-search">
            <input type="search" id="log-search-input" autocomplete="off" aria-label="<?= h('panel.logs.search.label') ?>" aria-describedby="log-search-hint"
                   placeholder="<?= h('panel.logs.search.placeholder') ?>">
            <button type="button" class="adv-clear" data-adv-clear="log-search-input" aria-label="<?= h('panel.search.clear') ?>" hidden><i class="ri-close-line" aria-hidden="true"></i></button>
        </div>
    </div>
    <div class="help-text search-hint" id="log-search-hint"><?= html('panel.logs.search.hint') ?></div>
    <p class="help-text log-retention-note"><i class="ri-time-line" aria-hidden="true"></i> <span><?= Html::e($retentionNote) ?></span></p>
    <?php foreach ($tables as $list => [$icon, $heads]): ?>
        <h2><i class="<?= $icon ?>" aria-hidden="true"></i> <?= h('panel.logs.' . $list . '.title') ?></h2>
        <?= Ui::log($list, (int) $lists[$list]['total'], $lists[$list], $heads) ?>
    <?php endforeach; ?>
</section>
