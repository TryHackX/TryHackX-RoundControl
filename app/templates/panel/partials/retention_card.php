<?php
declare(strict_types=1);

use App\Admin\LogRetention;
use App\Panel\Ui;
use App\Support\Html;

use function App\I18n\h;
use function App\I18n\html;

/**
 * @var array<string,mixed> $settings
 * @var string $csrf
 */
$ret = $settings['retention'];
?>
<div class="settings-card settings-card--wide retention-card" id="retention-card">
    <?= Ui::cardHead('ri-history-line', 'panel.retention.title') ?>
    <div class="settings-card-body">
        <p class="card-lead"><?= h('panel.retention.lead') ?></p>
        <form method="POST" data-ajax class="retention-form">
            <?= Ui::hidden($csrf, 'settings', 'log_retention_save') ?>
            <div class="retention-row">
                <label for="log_retention_days"><?= h('panel.retention.label') ?></label>
                <select id="log_retention_days" name="log_retention_days">
                    <?php foreach (LogRetention::OPTIONS as $days): ?>
                        <option value="<?= $days ?>"<?= $ret['days'] === $days ? ' selected' : '' ?>><?= h('panel.retention.opt_' . $days) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-small"><i class="ri-save-line" aria-hidden="true"></i> <?= h('panel.common.save') ?></button>
            </div>
        </form>
        <ul class="retention-rules help-text">
            <?php foreach (['logs', 'accounts', 'send', 'deleted', 'min'] as $rule): ?>
                <li><?= html('panel.retention.rule_' . $rule) ?></li>
            <?php endforeach; ?>
        </ul>
        <form method="POST" data-ajax class="retention-form retention-now" data-busy-label="<?= h('panel.retention.cleaning') ?>">
            <?= Ui::hidden($csrf, 'settings', 'log_cleanup_now') ?>
            <button type="submit" class="btn btn-small btn-secondary"><i class="ri-delete-bin-6-line" aria-hidden="true"></i> <?= h('panel.retention.clean_now') ?></button>
            <span class="help-text" id="retentionLast"><?= Html::e($ret['last']) ?></span>
        </form>
    </div>
</div>
